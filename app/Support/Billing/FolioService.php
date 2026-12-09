<?php

namespace App\Support\Billing;

use App\Enums\Outlet;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Payment;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\HotelSettings;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class FolioService
{
    // ------------------------------------------------------------------ folios

    public function primaryFolio(Booking $booking, ?User $actor = null): Folio
    {
        return DB::transaction(function () use ($booking, $actor) {
            // Lock the booking so two requests cannot both create its folio.
            Booking::query()->whereKey($booking->id)->lockForUpdate()->first();

            $folio = Folio::query()->where('booking_id', $booking->id)->where('is_primary', true)->first();

            if ($folio) {
                return $folio;
            }

            $folio = Folio::create([
                'booking_id' => $booking->id,
                'guest_id' => $booking->guest_id,
                'label' => 'Main',
                'is_primary' => true,
                'status' => Folio::OPEN,
                'created_by' => ($actor ?? Auth::user())?->id,
            ]);

            AuditLog::record('folio.opened', $folio, null, ['booking_id' => $booking->id, 'label' => 'Main'], $actor);

            return $folio;
        });
    }

    /** Closes a settled folio. A manager can close one with a balance by passing $allowBalance. */
    public function close(Folio $folio, bool $allowBalance = false, ?User $actor = null): Folio
    {
        return DB::transaction(function () use ($folio, $allowBalance, $actor) {
            $locked = $this->lockFolio($folio);

            if ($locked->status === Folio::CLOSED) {
                return $locked;
            }

            $balance = $locked->balance();

            if ($balance !== 0 && ! $allowBalance) {
                throw new LedgerException(sprintf(
                    'The folio still has a balance of %s%s (%s). Settle it first.',
                    HotelSettings::get('currency_symbol'),
                    number_format(abs($balance) / 100, 2),
                    $balance > 0 ? 'owed by the guest' : 'owed back to the guest',
                ));
            }

            $locked->update(['status' => Folio::CLOSED, 'closed_at' => now()]);

            AuditLog::record(
                'folio.closed',
                $locked,
                ['status' => Folio::OPEN],
                ['status' => Folio::CLOSED, 'balance' => $balance, 'closed_with_balance' => $balance !== 0],
                $actor,
            );

            return $locked;
        });
    }

    public function reopen(Folio $folio, string $reason, ?User $actor = null): Folio
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($folio, $reason, $actor) {
            $locked = $this->lockFolio($folio);

            if ($locked->status === Folio::OPEN) {
                return $locked;
            }

            $locked->update(['status' => Folio::OPEN, 'closed_at' => null]);

            AuditLog::record(
                'folio.reopened',
                $locked,
                ['status' => Folio::CLOSED],
                ['status' => Folio::OPEN, 'reason' => $reason],
                $actor,
            );

            return $locked;
        });
    }

    // ------------------------------------------------------------------ charges and credits

    public function postCharge(
        Folio $folio,
        Outlet $outlet,
        string $description,
        int $unitAmount,
        int $quantity = 1,
        CarbonInterface|string|null $businessDate = null,
        ?string $reference = null,
        ?User $actor = null,
    ): FolioItem {
        $description = trim($description);

        if ($description === '') {
            throw new LedgerException('A description is required.');
        }
        if ($quantity < 1) {
            throw new LedgerException('Quantity must be at least 1.');
        }
        if ($unitAmount <= 0) {
            throw new LedgerException('A charge must be more than zero. Use a credit to reduce the bill.');
        }

        return DB::transaction(function () use ($folio, $outlet, $description, $unitAmount, $quantity, $businessDate, $reference, $actor) {
            $locked = $this->lockOpenFolio($folio);

            $item = $this->createItem($locked, $outlet, 'manual', $description, $unitAmount, $quantity, $businessDate, $reference, null, $actor);

            AuditLog::record('folio.item_posted', $item, null, $this->itemSnapshot($item), $actor);

            return $item;
        });
    }

    /** Reduces the bill (a discount or goodwill). $amount is positive; it is stored as a negative entry. */
    public function postCredit(
        Folio $folio,
        string $description,
        int $amount,
        string $reason,
        Outlet $outlet = Outlet::Service,
        CarbonInterface|string|null $businessDate = null,
        ?User $actor = null,
    ): FolioItem {
        $description = trim($description);
        $reason = $this->requireReason($reason);

        if ($description === '') {
            throw new LedgerException('A description is required.');
        }
        if ($amount <= 0) {
            throw new LedgerException('A credit must be more than zero.');
        }

        return DB::transaction(function () use ($folio, $outlet, $description, $amount, $reason, $businessDate, $actor) {
            $locked = $this->lockOpenFolio($folio);

            $item = $this->createItem($locked, $outlet, 'credit', $description, -$amount, 1, $businessDate, null, $reason, $actor);

            AuditLog::record('folio.item_posted', $item, null, $this->itemSnapshot($item) + ['reason' => $reason], $actor);

            return $item;
        });
    }

    /** Fixes a mistake by posting the opposite entry. An entry can be reversed once, and a reversal cannot be reversed. */
    public function reverseItem(FolioItem $item, string $reason, ?User $actor = null): FolioItem
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($item, $reason, $actor) {
            $original = FolioItem::query()->whereKey($item->id)->lockForUpdate()->first();

            if (! $original) {
                throw new LedgerException('This entry no longer exists.');
            }

            $folio = $this->lockOpenFolio($original->folio);

            if ($original->reverses_item_id !== null) {
                throw new LedgerException('A reversal cannot be reversed. Post a new charge instead.');
            }
            if (FolioItem::query()->where('reverses_item_id', $original->id)->exists()) {
                throw new LedgerException('This entry has already been reversed.');
            }

            $reversal = FolioItem::create([
                'folio_id' => $folio->id,
                'outlet' => $original->outlet,
                'line_type' => 'reversal',
                'description' => mb_substr('Reversal: ' . $original->description, 0, 255),
                'quantity' => $original->quantity,
                'unit_amount' => -$original->unit_amount,
                'amount' => -$original->amount,
                'business_date' => now()->toDateString(),
                'reference' => $original->reference,
                'reason' => $reason,
                'reverses_item_id' => $original->id,
                'posted_by' => ($actor ?? Auth::user())?->id,
            ]);

            AuditLog::record(
                'folio.item_reversed',
                $reversal,
                $this->itemSnapshot($original),
                $this->itemSnapshot($reversal) + ['reason' => $reason],
                $actor,
            );

            return $reversal;
        });
    }

    /**
     * Posts the whole stay to the folio from the booking's stored price: one line per night
     * (extra-guest fees included), a promo discount line, and service charge and tax lines
     * when they were added on top. The lines always add up to the booking total.
     *
     * @return Collection<int, FolioItem>
     */
    public function postRoomCharges(Booking $booking, ?User $actor = null): Collection
    {
        $breakdown = $booking->price_breakdown ?? [];
        $nights = $breakdown['nights'] ?? [];

        if ($nights === []) {
            throw new LedgerException('This booking has no stored price breakdown to post.');
        }

        $folio = $this->primaryFolio($booking, $actor);

        return DB::transaction(function () use ($booking, $actor, $breakdown, $nights, $folio) {
            $locked = $this->lockOpenFolio($folio);

            if (FolioItem::query()->where('folio_id', $locked->id)->where('line_type', 'night')->exists()) {
                throw new LedgerException('Room charges have already been posted for this booking.');
            }

            $roomNumber = $booking->room?->room_number;
            $extraPerNight = intdiv((int) ($breakdown['extraPersonTotal'] ?? 0), count($nights));
            $firstNight = $nights[0]['date'];
            $items = new Collection();

            foreach ($nights as $night) {
                $items->push($this->createItem(
                    $locked,
                    Outlet::Rooms,
                    'night',
                    'Room ' . $roomNumber . ', night of ' . Carbon::parse($night['date'])->format('D d M Y'),
                    (int) $night['rate'] + $extraPerNight,
                    1,
                    $night['date'],
                    $booking->reference,
                    null,
                    $actor,
                ));
            }

            if ($booking->discount > 0) {
                $items->push($this->createItem(
                    $locked, Outlet::Rooms, 'discount', 'Promo code ' . ($breakdown['promoCode'] ?? 'discount'),
                    -$booking->discount, 1, $firstNight, $booking->reference, null, $actor,
                ));
            }

            if (! ($breakdown['serviceChargeIncluded'] ?? false) && $booking->service_charge > 0) {
                $items->push($this->createItem(
                    $locked, Outlet::Rooms, 'service_charge', 'Service charge',
                    $booking->service_charge, 1, $firstNight, $booking->reference, null, $actor,
                ));
            }

            if (! ($breakdown['taxIncluded'] ?? false) && $booking->tax > 0) {
                $items->push($this->createItem(
                    $locked, Outlet::Rooms, 'tax', 'Tax',
                    $booking->tax, 1, $firstNight, $booking->reference, null, $actor,
                ));
            }

            // Rounding in the price calculation can leave a few kobo of difference. Anything bigger is a bug.
            $difference = $booking->total - (int) $items->sum('amount');

            if ($difference !== 0) {
                if (abs($difference) > 100) {
                    throw new LedgerException(
                        'The room charges do not add up to the booking total. Nothing was posted.'
                    );
                }

                $items->push($this->createItem(
                    $locked, Outlet::Rooms, 'rounding', 'Rounding',
                    $difference, 1, $firstNight, $booking->reference, null, $actor,
                ));
            }

            AuditLog::record('folio.room_charges_posted', $locked, null, [
                'booking_id' => $booking->id,
                'lines' => $items->count(),
                'total' => $booking->total,
            ], $actor);

            return $items;
        });
    }

    // ------------------------------------------------------------------ payments

    /**
     * Records money received. A gateway payment is recorded once per gateway reference:
     * a repeated confirmation returns the payment already recorded.
     */
    public function recordPayment(
        Folio $folio,
        int $amount,
        PaymentMethod $method,
        ?string $reference = null,
        bool $isDeposit = false,
        ?string $note = null,
        ?User $actor = null,
        ?string $gatewayReference = null,
        CarbonInterface|null $paidAt = null,
    ): Payment {
        if ($amount <= 0) {
            throw new LedgerException('A payment must be more than zero.');
        }

        $gatewayReference = $gatewayReference !== null ? trim($gatewayReference) : null;

        if ($method === PaymentMethod::Gateway && ($gatewayReference === null || $gatewayReference === '')) {
            throw new LedgerException('An online payment needs its gateway reference.');
        }
        if ($method !== PaymentMethod::Gateway) {
            $gatewayReference = null;
        }

        try {
            return DB::transaction(function () use ($folio, $amount, $method, $reference, $isDeposit, $note, $actor, $gatewayReference, $paidAt) {
                if ($gatewayReference !== null) {
                    $existing = Payment::query()->where('gateway_reference', $gatewayReference)->first();

                    if ($existing) {
                        return $this->sameGatewayPayment($existing, $folio, $amount);
                    }
                }

                $locked = $this->lockFolio($folio);

                $payment = Payment::create([
                    'folio_id' => $locked->id,
                    'amount' => $amount,
                    'method' => $method,
                    'type' => $isDeposit ? PaymentType::Deposit : PaymentType::Payment,
                    'reference' => $reference !== null && trim($reference) !== '' ? trim($reference) : null,
                    'gateway_reference' => $gatewayReference,
                    'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null,
                    'received_by' => ($actor ?? Auth::user())?->id,
                    'paid_at' => $paidAt ?? now(),
                ]);

                AuditLog::record('payment.recorded', $payment, null, $this->paymentSnapshot($payment), $actor);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two identical confirmations arrived at the same moment: the second gets the first one's payment.
            $existing = $gatewayReference !== null
                ? Payment::query()->where('gateway_reference', $gatewayReference)->first()
                : null;

            if ($existing) {
                return $this->sameGatewayPayment($existing, $folio, $amount);
            }

            throw $e;
        }
    }

    /** Corrects a wrongly recorded payment with an opposite entry. Refunds of real money come in a later step. */
    public function reversePayment(Payment $payment, string $reason, ?User $actor = null): Payment
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($payment, $reason, $actor) {
            $original = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();

            if (! $original) {
                throw new LedgerException('This payment no longer exists.');
            }

            if ($original->amount <= 0 || ! in_array($original->type, [PaymentType::Payment, PaymentType::Deposit], true)) {
                throw new LedgerException('Only a received payment can be reversed.');
            }
            if ($original->method === PaymentMethod::Gateway) {
                throw new LedgerException('Online payments are refunded through the gateway, not reversed.');
            }
            if (Payment::query()->where('original_payment_id', $original->id)->exists()) {
                throw new LedgerException('This payment has already been refunded or reversed.');
            }

            $this->lockFolio($original->folio);

            $reversal = Payment::create([
                'folio_id' => $original->folio_id,
                'amount' => -$original->amount,
                'method' => $original->method,
                'type' => PaymentType::Reversal,
                'reference' => $original->reference,
                'original_payment_id' => $original->id,
                'reason' => $reason,
                'received_by' => ($actor ?? Auth::user())?->id,
                'paid_at' => now(),
            ]);

            AuditLog::record(
                'payment.reversed',
                $reversal,
                $this->paymentSnapshot($original),
                $this->paymentSnapshot($reversal) + ['reason' => $reason],
                $actor,
            );

            return $reversal;
        });
    }

    // ------------------------------------------------------------------ deposit and room charges at check-in

    /** The deposit still to be paid for a booking, in kobo. A reversed deposit does not count as paid. */
    public function depositDue(Booking $booking): int
    {
        $folio = Folio::query()->where('booking_id', $booking->id)->where('is_primary', true)->first();
        $paid = 0;

        if ($folio) {
            $adjusted = Payment::query()
                ->where('folio_id', $folio->id)
                ->whereNotNull('original_payment_id')
                ->pluck('original_payment_id');

            $paid = (int) Payment::query()
                ->where('folio_id', $folio->id)
                ->where('type', PaymentType::Deposit->value)
                ->whereNotIn('id', $adjusted)
                ->sum('amount');
        }

        return max(0, $booking->deposit_required - $paid);
    }

    /** Posts the room charges unless they are already on the bill. Returns the new lines (empty if already posted). */
    public function ensureRoomCharges(Booking $booking, ?User $actor = null): Collection
    {
        $folio = Folio::query()->where('booking_id', $booking->id)->where('is_primary', true)->first();

        if ($folio && FolioItem::query()->where('folio_id', $folio->id)->where('line_type', 'night')->exists()) {
            return new Collection();
        }

        return $this->postRoomCharges($booking, $actor);
    }

    // ------------------------------------------------------------------ helpers

    private function sameGatewayPayment(Payment $existing, Folio $folio, int $amount): Payment
    {
        if ($existing->folio_id !== $folio->id || $existing->amount !== $amount) {
            throw new LedgerException('This gateway reference was already used for a different payment.');
        }

        return $existing;
    }

    private function requireReason(string $reason): string
    {
        $reason = mb_substr(trim($reason), 0, 255);

        if (mb_strlen($reason) < 3) {
            throw new LedgerException('A reason is required.');
        }

        return $reason;
    }

    private function lockFolio(Folio $folio): Folio
    {
        $locked = Folio::query()->whereKey($folio->id)->lockForUpdate()->first();

        if (! $locked) {
            throw new LedgerException('This folio no longer exists.');
        }

        return $locked;
    }

    private function lockOpenFolio(Folio $folio): Folio
    {
        $locked = $this->lockFolio($folio);

        if ($locked->status !== Folio::OPEN) {
            throw new LedgerException('This folio is closed. A manager can reopen it.');
        }

        return $locked;
    }

    private function createItem(
        Folio $folio,
        Outlet $outlet,
        string $lineType,
        string $description,
        int $unitAmount,
        int $quantity,
        CarbonInterface|string|null $date,
        ?string $reference,
        ?string $reason,
        ?User $actor,
    ): FolioItem {
        return FolioItem::create([
            'folio_id' => $folio->id,
            'outlet' => $outlet,
            'line_type' => $lineType,
            'description' => mb_substr($description, 0, 255),
            'quantity' => $quantity,
            'unit_amount' => $unitAmount,
            'amount' => $unitAmount * $quantity,
            'business_date' => $date === null ? now()->toDateString() : (is_string($date) ? $date : $date->toDateString()),
            'reference' => $reference,
            'reason' => $reason,
            'posted_by' => ($actor ?? Auth::user())?->id,
        ]);
    }

    private function itemSnapshot(FolioItem $item): array
    {
        return [
            'outlet' => $item->outlet->value,
            'line_type' => $item->line_type,
            'description' => $item->description,
            'quantity' => $item->quantity,
            'amount' => $item->amount,
        ];
    }

    private function paymentSnapshot(Payment $payment): array
    {
        return [
            'folio_id' => $payment->folio_id,
            'amount' => $payment->amount,
            'method' => $payment->method->value,
            'type' => $payment->type->value,
            'reference' => $payment->reference,
        ];
    }
}