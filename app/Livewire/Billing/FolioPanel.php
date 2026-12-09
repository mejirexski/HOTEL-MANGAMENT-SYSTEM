<?php

namespace App\Livewire\Billing;

use App\Enums\BookingStatus;
use App\Enums\Outlet;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Payment;
use App\Support\Billing\BillingAccess;
use App\Support\Billing\FolioService;
use App\Support\Billing\LedgerException;
use App\Support\HotelSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class FolioPanel extends Component
{
    public Booking $booking;

    public string $error = '';
    public string $notice = '';
    public string $panel = '';

    public string $payAmount = '';
    public string $payMethod = 'cash';
    public string $payReference = '';
    public bool $payDeposit = false;
    public string $payNote = '';

    public string $chargeOutlet = 'service';
    public string $chargeDescription = '';
    public string $chargeAmount = '';
    public string $chargeQuantity = '1';

    public string $creditDescription = '';
    public string $creditAmount = '';
    public string $creditReason = '';

    // Locked: set only by startReverseItem / startReversePayment, never by the browser.
    #[Locked]
    public string $reverseKind = '';

    #[Locked]
    public ?int $reverseId = null;

    public string $reverseReason = '';
    public string $reopenReason = '';

    public function mount(Booking $booking): void
    {
        abort_unless(BillingAccess::canView(), 403);

        $this->booking = $booking;
    }

    // ------------------------------------------------------------------ helpers

    private function service(): FolioService
    {
        return app(FolioService::class);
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

    private function depositDue(?Folio $folio): int
    {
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

        return max(0, $this->booking->deposit_required - $paid);
    }

    // ------------------------------------------------------------------ panels

    public function openPanel(string $name): void
    {
        if (! in_array($name, ['payment', 'charge', 'credit', 'reopen'], true)) {
            return;
        }

        in_array($name, ['credit', 'reopen'], true) ? $this->authorizeAdjust() : $this->authorizePost();

        $this->closePanel();
        $this->begin();
        $this->panel = $name;
    }

    public function closePanel(): void
    {
        $this->panel = '';
        $this->reset([
            'payAmount', 'payReference', 'payNote',
            'chargeDescription', 'chargeAmount',
            'creditDescription', 'creditAmount', 'creditReason',
            'reverseKind', 'reverseId', 'reverseReason', 'reopenReason',
        ]);
        $this->payMethod = 'cash';
        $this->payDeposit = false;
        $this->chargeOutlet = 'service';
        $this->chargeQuantity = '1';
        $this->resetValidation();
    }

    public function fillBalance(): void
    {
        $this->authorizePost();

        $folio = $this->folio();
        $balance = $folio ? $folio->balance() : $this->booking->total;

        if ($balance > 0) {
            $this->payAmount = $this->plain($balance / 100);
        }
    }

    public function fillDeposit(): void
    {
        $this->authorizePost();

        $due = $this->depositDue($this->folio());

        if ($due > 0) {
            $this->payAmount = $this->plain($due / 100);
            $this->payDeposit = true;
        }
    }

    // ------------------------------------------------------------------ room charges

    public function postRoomCharges(): void
    {
        $this->authorizePost();
        $this->begin();

        if (! in_array($this->booking->status, [BookingStatus::Confirmed, BookingStatus::CheckedIn, BookingStatus::CheckedOut], true)) {
            $this->error = 'Room charges are posted for confirmed or checked-in bookings.';

            return;
        }

        try {
            $this->service()->postRoomCharges($this->booking, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = 'Room charges posted.';
    }

    // ------------------------------------------------------------------ payments

    public function submitPayment(): void
    {
        $this->authorizePost();
        $this->begin();

        $this->validate([
            'payAmount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'payMethod' => ['required', Rule::in([
                PaymentMethod::Cash->value,
                PaymentMethod::Transfer->value,
                PaymentMethod::PosTerminal->value,
            ])],
            'payReference' => ['nullable', 'string', 'max:100'],
            'payNote' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $folio = $this->service()->primaryFolio($this->booking, Auth::user());

            $this->service()->recordPayment(
                $folio,
                $this->kobo($this->payAmount),
                PaymentMethod::from($this->payMethod),
                $this->payReference,
                $this->payDeposit,
                $this->payNote,
                Auth::user(),
            );
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Payment recorded.';
    }

    // ------------------------------------------------------------------ charges and credits

    public function submitCharge(): void
    {
        $this->authorizePost();
        $this->begin();

        $this->validate([
            'chargeOutlet' => ['required', Rule::enum(Outlet::class)],
            'chargeDescription' => ['required', 'string', 'max:200'],
            'chargeAmount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'chargeQuantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        if (! in_array($this->booking->status, [BookingStatus::Confirmed, BookingStatus::CheckedIn], true)) {
            $this->error = 'Charges can be added to a confirmed or checked-in booking.';

            return;
        }

        try {
            $folio = $this->service()->primaryFolio($this->booking, Auth::user());

            $this->service()->postCharge(
                $folio,
                Outlet::from($this->chargeOutlet),
                $this->chargeDescription,
                $this->kobo($this->chargeAmount),
                (int) $this->chargeQuantity,
                null,
                $this->booking->reference,
                Auth::user(),
            );
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Charge added.';
    }

    public function submitCredit(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $this->validate([
            'creditDescription' => ['required', 'string', 'max:200'],
            'creditAmount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'creditReason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $folio = $this->folio();

        if (! $folio) {
            $this->error = 'There is no bill yet. Post the room charges first.';

            return;
        }

        try {
            $this->service()->postCredit(
                $folio,
                $this->creditDescription,
                $this->kobo($this->creditAmount),
                $this->creditReason,
                Outlet::Service,
                null,
                Auth::user(),
            );
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Credit added.';
    }

    // ------------------------------------------------------------------ reversals

    public function startReverseItem(int $id): void
    {
        $this->authorizeAdjust();
        $this->closePanel();
        $this->begin();

        $this->reverseKind = 'item';
        $this->reverseId = $id;
        $this->panel = 'reverse';
    }

    public function startReversePayment(int $id): void
    {
        $this->authorizeAdjust();
        $this->closePanel();
        $this->begin();

        $this->reverseKind = 'payment';
        $this->reverseId = $id;
        $this->panel = 'reverse';
    }

    public function submitReverse(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $this->validate(['reverseReason' => ['required', 'string', 'min:3', 'max:255']]);

        $folio = $this->folio();

        if (! $folio || $this->reverseId === null) {
            $this->error = 'Nothing to reverse.';

            return;
        }

        try {
            if ($this->reverseKind === 'item') {
                $item = FolioItem::query()->where('folio_id', $folio->id)->findOrFail($this->reverseId);
                $this->service()->reverseItem($item, $this->reverseReason, Auth::user());
            } else {
                $payment = Payment::query()->where('folio_id', $folio->id)->findOrFail($this->reverseId);
                $this->service()->reversePayment($payment, $this->reverseReason, Auth::user());
            }
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Reversed.';
    }

    // ------------------------------------------------------------------ close and reopen

    public function closeFolio(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $folio = $this->folio();

        if (! $folio) {
            $this->error = 'There is no bill to close yet.';

            return;
        }

        try {
            $this->service()->close($folio, false, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = 'Bill closed.';
    }

    public function submitReopen(): void
    {
        $this->authorizeAdjust();
        $this->begin();

        $this->validate(['reopenReason' => ['required', 'string', 'min:3', 'max:255']]);

        $folio = $this->folio();

        if (! $folio) {
            return;
        }

        try {
            $this->service()->reopen($folio, $this->reopenReason, Auth::user());
        } catch (LedgerException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->closePanel();
        $this->notice = 'Bill reopened.';
    }

    // ------------------------------------------------------------------ render

    public function render()
    {
        $folio = $this->folio();

        $items = collect();
        $payments = collect();
        $reversedItemIds = [];
        $adjustedPaymentIds = [];
        $totals = ['charges' => 0, 'credits' => 0, 'payments' => 0, 'balance' => 0];
        $hasRoomCharges = false;

        if ($folio) {
            $items = FolioItem::query()->where('folio_id', $folio->id)->orderBy('business_date')->orderBy('id')->get();
            $payments = Payment::query()->where('folio_id', $folio->id)->with('receiver:id,name')->orderBy('paid_at')->orderBy('id')->get();

            $reversedItemIds = $items->pluck('reverses_item_id')->filter()->all();
            $adjustedPaymentIds = $payments->pluck('original_payment_id')->filter()->all();
            $totals = $folio->totals();
            $hasRoomCharges = $items->contains(fn (FolioItem $item) => $item->line_type === 'night');
        }

        $status = $this->booking->status;

        return view('livewire.billing.folio-panel', [
            'folio' => $folio,
            'items' => $items,
            'payments' => $payments,
            'reversedItemIds' => $reversedItemIds,
            'adjustedPaymentIds' => $adjustedPaymentIds,
            'totals' => $totals,
            'canPost' => BillingAccess::canPost(),
            'canAdjust' => BillingAccess::canAdjust(),
            'folioOpen' => ! $folio || $folio->isOpen(),
            'canPostCharges' => in_array($status, [BookingStatus::Confirmed, BookingStatus::CheckedIn], true),
            'canPostRoomCharges' => ! $hasRoomCharges
                && in_array($status, [BookingStatus::Confirmed, BookingStatus::CheckedIn, BookingStatus::CheckedOut], true),
            'depositDue' => $this->depositDue($folio),
            'symbol' => HotelSettings::get('currency_symbol'),
            'methods' => [PaymentMethod::Cash, PaymentMethod::Transfer, PaymentMethod::PosTerminal],
            'outlets' => [Outlet::Bar, Outlet::Restaurant, Outlet::Gym, Outlet::Service],
        ]);
    }
}