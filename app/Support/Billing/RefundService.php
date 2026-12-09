<?php

namespace App\Support\Billing;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Enums\RefundStatus;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\Bookings\BookingActions;
use App\Support\HotelSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RefundService
{
    /** The ways a refund can be paid out by hand. Online payments are refunded through the gateway. */
    private const PAYOUT_METHODS = [PaymentMethod::Cash, PaymentMethod::Transfer, PaymentMethod::PosTerminal];

    public function __construct(private readonly FolioService $folios)
    {
    }

    /** What can still be refunded for a payment: its amount, less refunds and reversals, less pending requests. */
    public function refundable(Payment $payment, ?RefundRequest $ignore = null): int
    {
        if ($payment->amount <= 0 || ! in_array($payment->type, [PaymentType::Payment, PaymentType::Deposit], true)) {
            return 0;
        }

        // Refunds and reversals are stored as negative payments linked to the original.
        $returned = abs((int) Payment::query()->where('original_payment_id', $payment->id)->sum('amount'));

        $pending = (int) RefundRequest::query()
            ->where('payment_id', $payment->id)
            ->where('status', RefundStatus::Pending->value)
            ->when($ignore, fn ($query) => $query->where('id', '!=', $ignore->id))
            ->sum('amount');

        return max(0, $payment->amount - $returned - $pending);
    }

    // ------------------------------------------------------------------ asking

    public function request(Payment $payment, int $amount, string $reason, ?PaymentMethod $method = null, ?User $actor = null): RefundRequest
    {
        $actor ??= Auth::user();

        if (! BillingAccess::canPost($actor)) {
            throw new LedgerException('You do not have permission to ask for a refund.');
        }

        $reason = $this->requireReason($reason);

        if ($amount <= 0) {
            throw new LedgerException('A refund must be more than zero.');
        }

        return DB::transaction(function () use ($payment, $amount, $reason, $method, $actor) {
            // Locking the payment makes two requests for the same money line up one after the other.
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new LedgerException('This payment no longer exists.');
            }
            if ($locked->method === PaymentMethod::Gateway) {
                throw new LedgerException('Online payments are refunded through the gateway, not here.');
            }
            if ($locked->amount <= 0 || ! in_array($locked->type, [PaymentType::Payment, PaymentType::Deposit], true)) {
                throw new LedgerException('Only a received payment can be refunded.');
            }

            $available = $this->refundable($locked);

            if ($available === 0) {
                throw new LedgerException('Nothing is left to refund for this payment.');
            }
            if ($amount > $available) {
                throw new LedgerException('At most ' . $this->money($available) . ' can still be refunded for this payment.');
            }

            $method ??= $locked->method;

            if (! in_array($method, self::PAYOUT_METHODS, true)) {
                throw new LedgerException('A refund can be paid out in cash, by transfer or on the POS terminal.');
            }

            $request = RefundRequest::create([
                'folio_id' => $locked->folio_id,
                'payment_id' => $locked->id,
                'amount' => $amount,
                'method' => $method,
                'reason' => $reason,
                'status' => RefundStatus::Pending,
                'requested_by' => $actor->id,
            ]);

            AuditLog::record('refund.requested', $request, null, $this->snapshot($request), $actor);

            return $request;
        });
    }

    /** The person who asked (or a manager) takes a pending request back. */
    public function withdraw(RefundRequest $request, ?User $actor = null): RefundRequest
    {
        $actor ??= Auth::user();

        return DB::transaction(function () use ($request, $actor) {
            $locked = $this->lockPending($request);

            if (! $actor || ($locked->requested_by !== $actor->id && ! BillingAccess::canAdjust($actor))) {
                throw new LedgerException('Only the person who asked, or a manager, can withdraw a refund request.');
            }

            $locked->update([
                'status' => RefundStatus::Cancelled,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            AuditLog::record('refund.withdrawn', $locked, ['status' => RefundStatus::Pending->value], $this->snapshot($locked), $actor);

            return $locked;
        });
    }

    // ------------------------------------------------------------------ deciding

    /** A manager approves: the refund is recorded as a negative payment linked to the original. */
    public function approve(RefundRequest $request, ?string $note = null, ?User $actor = null): RefundRequest
    {
        $actor ??= Auth::user();

        if (! BillingAccess::canAdjust($actor)) {
            throw new LedgerException('Only a manager can approve a refund.');
        }

        return DB::transaction(function () use ($request, $note, $actor) {
            $locked = $this->lockPending($request);

            if ($locked->requested_by === $actor->id && ! $actor->hasRole('owner')) {
                throw new LedgerException('A refund must be approved by someone other than the person who asked for it.');
            }

            $original = Payment::query()->whereKey($locked->payment_id)->lockForUpdate()->first();

            if (! $original) {
                throw new LedgerException('The payment for this refund no longer exists.');
            }

            // Look again: the payment may have been reversed or refunded since the request was made.
            $available = $this->refundable($original, $locked);

            if ($locked->amount > $available) {
                throw new LedgerException(
                    'Only ' . $this->money($available) . ' can still be refunded for this payment, so this request cannot be approved.'
                );
            }

            $refund = Payment::create([
                'folio_id' => $locked->folio_id,
                'amount' => -$locked->amount,
                'method' => $locked->method,
                'type' => PaymentType::Refund,
                'reference' => $original->reference,
                'original_payment_id' => $original->id,
                'reason' => $locked->reason,
                'received_by' => $actor->id,
                'paid_at' => now(),
            ]);

            $locked->update([
                'status' => RefundStatus::Approved,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $this->clean($note),
                'refund_payment_id' => $refund->id,
            ]);

            AuditLog::record(
                'refund.approved',
                $locked,
                ['status' => RefundStatus::Pending->value],
                $this->snapshot($locked) + ['refund_payment_id' => $refund->id],
                $actor,
            );

            $this->closeSettledFolio($locked, $actor);

            return $locked;
        });
    }

    public function reject(RefundRequest $request, string $note, ?User $actor = null): RefundRequest
    {
        $actor ??= Auth::user();

        if (! BillingAccess::canAdjust($actor)) {
            throw new LedgerException('Only a manager can reject a refund.');
        }

        $note = $this->requireReason($note);

        return DB::transaction(function () use ($request, $note, $actor) {
            $locked = $this->lockPending($request);

            $locked->update([
                'status' => RefundStatus::Rejected,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            AuditLog::record('refund.rejected', $locked, ['status' => RefundStatus::Pending->value], $this->snapshot($locked), $actor);

            return $locked;
        });
    }

    // ------------------------------------------------------------------ cancellations

    /**
     * What the cancellation terms allow back for a booking's payments.
     *
     * @return array{amount: int, reason: string}
     */
    public function suggestedRefundOnCancellation(Booking $booking): array
    {
        $folio = Folio::query()->where('booking_id', $booking->id)->where('is_primary', true)->first();
        $net = $folio ? max(0, (int) Payment::query()->where('folio_id', $folio->id)->sum('amount')) : 0;

        if ($net === 0) {
            return ['amount' => 0, 'reason' => 'No payments have been received.'];
        }

        $terms = app(BookingActions::class)->cancellationTerms($booking);

        if (! $terms['refundable']) {
            return ['amount' => 0, 'reason' => 'This is a non-refundable rate: the payments are kept.'];
        }
        if (! $terms['within_free_window']) {
            return ['amount' => 0, 'reason' => 'Free cancellation has ended: the payments are kept.'];
        }

        return ['amount' => $net, 'reason' => 'Free cancellation applies: the payments can be refunded in full.'];
    }

    // ------------------------------------------------------------------ helpers

    private function lockPending(RefundRequest $request): RefundRequest
    {
        $locked = RefundRequest::query()->whereKey($request->id)->lockForUpdate()->first();

        if (! $locked) {
            throw new LedgerException('This refund request no longer exists.');
        }
        if ($locked->status !== RefundStatus::Pending) {
            throw new LedgerException('This refund request has already been ' . strtolower($locked->status->value) . '.');
        }

        return $locked;
    }

    /** After a refund, a bill that is back to zero on a booking that is over is closed. */
    private function closeSettledFolio(RefundRequest $request, User $actor): void
    {
        $folio = Folio::query()->find($request->folio_id);
        $booking = $folio?->booking;

        if (! $folio || ! $folio->isOpen() || ! $booking) {
            return;
        }

        if (! in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::NoShow, BookingStatus::CheckedOut], true)) {
            return;
        }

        if ($folio->balance() === 0) {
            $this->folios->close($folio, false, $actor);
        }
    }

    private function requireReason(string $text): string
    {
        $text = mb_substr(trim($text), 0, 255);

        if (mb_strlen($text) < 3) {
            throw new LedgerException('A reason is required.');
        }

        return $text;
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 255);
    }

    private function money(int $kobo): string
    {
        return HotelSettings::get('currency_symbol') . number_format(abs($kobo) / 100, 2);
    }

    private function snapshot(RefundRequest $request): array
    {
        return [
            'payment_id' => $request->payment_id,
            'amount' => $request->amount,
            'method' => $request->method->value,
            'reason' => $request->reason,
            'status' => $request->status->value,
        ];
    }
}