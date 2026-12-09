<?php

namespace App\Livewire\Billing;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Enums\RefundStatus;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Support\Billing\BillingAccess;
use App\Support\Billing\LedgerException;
use App\Support\Billing\RefundService;
use App\Support\HotelSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RefundPanel extends Component
{
    public Booking $booking;

    public string $error = '';
    public string $notice = '';

    // '', 'request', 'approve' or 'reject'
    public string $panel = '';

    // Locked: set only by the open... methods below, never by the browser.
    #[Locked]
    public ?int $paymentId = null;

    #[Locked]
    public ?int $requestId = null;

    public string $amount = '';
    public string $method = 'cash';
    public string $reason = '';
    public string $note = '';

    public function mount(Booking $booking): void
    {
        abort_unless(BillingAccess::canView(), 403);

        $this->booking = $booking;
    }

    // ------------------------------------------------------------------ helpers

    private function refunds(): RefundService
    {
        return app(RefundService::class);
    }

    private function folio(): ?Folio
    {
        return Folio::query()
            ->where('booking_id', $this->booking->id)
            ->where('is_primary', true)
            ->first();
    }

    private function kobo(string $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function authorizePost(): void
    {
        abort_unless(BillingAccess::canPost(), 403);
    }

    private function authorizeAdjust(): void
    {
        abort_unless(BillingAccess::canAdjust(), 403);
    }

    private function begin(): void
    {
        $this->error = '';
        $this->notice = '';
    }

    /** @return array<int, string> */
    private function payoutValues(): array
    {
        return [PaymentMethod::Cash->value, PaymentMethod::Transfer->value, PaymentMethod::PosTerminal->value];
    }

    private function ownRequest(): ?RefundRequest
    {
        $folio = $this->folio();

        if (! $folio || $this->requestId === null) {
            return null;
        }

        return RefundRequest::query()->where('folio_id', $folio->id)->find($this->requestId);
    }

    private function money(int $kobo): string
    {
        return HotelSettings::get('currency_symbol') . number_format(abs($kobo) / 100, 2);
    }

    // ------------------------------------------------------------------ panels

    public function closePanel(): void
    {
        $this->panel = '';
        $this->reset(['paymentId', 'requestId', 'amount', 'reason', 'note']);
        $this->method = 'cash';
        $this->resetValidation();
    }

    public function openRequest(int $paymentId): void
    {
        $this->authorizePost();
        $this->closePanel();
        $this->begin();

        $folio = $this->folio();
        $payment = $folio ? Payment::query()->where('folio_id', $folio->id)->find($paymentId) : null;

        if (! $payment) {
            $this->error = 'That payment was not found.';

            return;
        }
        if ($payment->method === PaymentMethod::Gateway) {
            $this->error = 'Online payments are refunded through the gateway, not here.';

            return;
        }

        $available = $this->refunds()->refundable($payment);

        if ($available <= 0) {
            $this->error = 'Nothing is left to refund for this payment.';

            return;
        }

        $this->paymentId = $payment->id;
        $this->amount = $this->plain($available / 100);
        $this->method = $payment->method->value;
        $this->panel = 'request';
    }

    public function openApprove(int $requestId): void
    {
        $this->authorizeAdjust();
        $this->closePanel();
        $this->begin();

        $this->requestId = $requestId;
        $this->panel = 'approve';
    }

    public function openReject(int $requestId): void
    {
        $this->authorizeAdjust();
        $this->closePanel();
        $this->begin();

        $this->requestId = $requestId;
        $this->panel = 'reject';
    }

    // ------------------------------------------------------------------ asking

    public function submitRequest(): void
    {
        $this->authorizePost();
        $this->begin();

        $this->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'method' => ['required', Rule::in($this->payoutValues())],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $folio = $this->folio();
        $payment = $folio && $this->paymentId !== null
            ? Payment::query()->where('folio_id', $folio->id)->find($this->paymentId)
            : null;

        if (! $payment) {
            $this->error = 'That payment was not found.';

            return;
        }

        try {
            $this->refunds()->request(
                $payment,
                $this->kobo($this->amount),
                $this->reason,
                PaymentMethod::from($this->method),
                Auth::user(),
            );
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Refund requested. A manager must approve it.';
    }

    /** For a cancelled booking: asks for the refund the cancellation terms allow, across its payments. */
    public function requestSuggested(): void
    {
        $this->authorizePost();
        $this->begin();

        $folio = $this->folio();

        if (! $folio || ! in_array($this->booking->status, [BookingStatus::Cancelled, BookingStatus::NoShow], true)) {
            $this->error = 'This only applies to a cancelled booking.';

            return;
        }

        $guide = $this->refunds()->suggestedRefundOnCancellation($this->booking);

        if ($guide['amount'] <= 0) {
            $this->error = $guide['reason'];

            return;
        }

        $left = $guide['amount'];
        $requested = 0;

        $payments = Payment::query()
            ->where('folio_id', $folio->id)
            ->where('amount', '>', 0)
            ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])
            ->where('method', '!=', PaymentMethod::Gateway->value)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get();

        try {
            foreach ($payments as $payment) {
                if ($left <= 0) {
                    break;
                }

                $take = min($left, $this->refunds()->refundable($payment));

                if ($take <= 0) {
                    continue;
                }

                $this->refunds()->request(
                    $payment,
                    $take,
                    'Cancelled booking ' . $this->booking->reference . ': ' . $guide['reason'],
                    null,
                    Auth::user(),
                );

                $left -= $take;
                $requested += $take;
            }
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        if ($requested === 0) {
            $this->error = 'Nothing can be refunded by hand. Online payments are refunded through the gateway.';

            return;
        }

        $this->notice = 'Refund of ' . $this->money($requested) . ' requested. A manager must approve it.';
    }

    public function withdraw(int $requestId): void
    {
        $this->authorizePost();
        $this->begin();

        $this->requestId = $requestId;
        $request = $this->ownRequest();
        $this->requestId = null;

        if (! $request) {
            $this->error = 'That request was not found.';

            return;
        }

        try {
            $this->refunds()->withdraw($request, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = 'Refund request withdrawn.';
    }

    // ------------------------------------------------------------------ deciding

    public function submitApprove(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $this->validate(['note' => ['nullable', 'string', 'max:255']]);

        $request = $this->ownRequest();

        if (! $request) {
            $this->error = 'That request was not found.';

            return;
        }

        try {
            $this->refunds()->approve($request, $this->note, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->flash('status', 'Refund approved and recorded on the bill.');

        // Reload the page so the Bill card shows the refund.
        $this->redirect(route('bookings.show', $this->booking));
    }

    public function submitReject(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $this->validate(['note' => ['required', 'string', 'min:3', 'max:255']]);

        $request = $this->ownRequest();

        if (! $request) {
            $this->error = 'That request was not found.';

            return;
        }

        try {
            $this->refunds()->reject($request, $this->note, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Refund request rejected.';
    }

    // ------------------------------------------------------------------ render

    public function render()
    {
        $folio = $this->folio();
        $refunds = $this->refunds();

        $rows = collect();
        $requests = collect();

        if ($folio) {
            $rows = Payment::query()
                ->where('folio_id', $folio->id)
                ->where('amount', '>', 0)
                ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])
                ->orderBy('paid_at')
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment) => ['payment' => $payment, 'refundable' => $refunds->refundable($payment)])
                ->filter(fn (array $row) => $row['refundable'] > 0)
                ->values();

            $requests = RefundRequest::query()
                ->where('folio_id', $folio->id)
                ->with(['requester:id,name', 'decider:id,name'])
                ->orderByDesc('id')
                ->get();
        }

        $suggestion = in_array($this->booking->status, [BookingStatus::Cancelled, BookingStatus::NoShow], true) && $rows->isNotEmpty()
            ? $refunds->suggestedRefundOnCancellation($this->booking)
            : null;

        $target = $this->panel === 'request' && $this->paymentId !== null
            ? Payment::query()->find($this->paymentId)
            : null;

        $decisionRequest = in_array($this->panel, ['approve', 'reject'], true) ? $this->ownRequest() : null;

        return view('livewire.billing.refund-panel', [
            'rows' => $rows,
            'requests' => $requests,
            'suggestion' => $suggestion,
            'target' => $target,
            'decisionRequest' => $decisionRequest,
            'canPost' => BillingAccess::canPost(),
            'canAdjust' => BillingAccess::canAdjust(),
            'userId' => Auth::id(),
            'isOwner' => Auth::user()->hasRole('owner'),
            'symbol' => HotelSettings::get('currency_symbol'),
            'methods' => [PaymentMethod::Cash, PaymentMethod::Transfer, PaymentMethod::PosTerminal],
        ]);
    }
}