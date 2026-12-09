<?php

namespace App\Livewire\Bookings;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\Room;
use App\Support\Billing\BillingAccess;
use App\Support\Billing\FolioService;
use App\Support\Billing\LedgerException;
use App\Support\Bookings\BookingActions;
use App\Support\Bookings\BookingException;
use App\Support\Bookings\FrontDeskActions;
use App\Support\Bookings\WaitlistService;
use App\Support\GuestAccess;
use App\Support\HotelSettings;
use App\Support\Pricing\PricingException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

class BookingDetail extends Component
{
    private const VIEW_ROLES = ['owner', 'general-manager', 'receptionist', 'cashier'];
    private const MANAGE_ROLES = ['owner', 'general-manager', 'receptionist'];

    public Booking $booking;

    public string $actionError = '';

    // Cancel
    public bool $showCancel = false;
    public string $cancelReason = '';

    // Change dates
    public bool $showChange = false;
    public string $newCheckIn = '';
    public string $newCheckOut = '';
    public string $newAdults = '';
    public string $newChildren = '';
    public string $newRoomId = '';
    public ?array $preview = null;

    // Check in
    public bool $showCheckIn = false;
    public bool $identityConfirmed = false;
    public string $checkInRoomId = '';
    public string $depositAmount = '';
    public string $depositMethod = 'cash';
    public string $depositReference = '';
    public bool $waiveDeposit = false;
    public string $waiveNote = '';
    public string $earlyFee = '';

    // Check out
    public bool $showCheckOut = false;
    public string $settleAmount = '';
    public string $settleMethod = 'cash';
    public string $settleReference = '';
    public bool $overrideBalance = false;
    public string $overrideNote = '';
    public string $lateFee = '';

    // Move room
    public bool $showMove = false;
    public string $moveRoomId = '';
    public string $moveReason = '';

    public function mount(Booking $booking): void
    {
        abort_unless(Auth::user()->hasAnyRole(self::VIEW_ROLES), 403);

        $this->booking = $booking;

        // Links from the front desk open the right panel straight away (?open=checkin, checkout or move).
        $open = request()->query('open');

        if (is_string($open) && $this->canManage()) {
            match ($open) {
                'checkin' => $this->openCheckIn(),
                'checkout' => $this->openCheckOut(),
                'move' => $this->openMove(),
                default => null,
            };
        }
    }

    // ------------------------------------------------------------------ helpers

    private function canManage(): bool
    {
        return Auth::user()->hasAnyRole(self::MANAGE_ROLES);
    }

    private function authorizeManage(): void
    {
        abort_unless($this->canManage(), 403);
    }

    private function actions(): BookingActions
    {
        return app(BookingActions::class);
    }

    private function frontDesk(): FrontDeskActions
    {
        return app(FrontDeskActions::class);
    }

    private function billing(): FolioService
    {
        return app(FolioService::class);
    }

    private function primaryFolio(): ?Folio
    {
        return Folio::query()
            ->where('booking_id', $this->booking->id)
            ->where('is_primary', true)
            ->first();
    }

    /** @return array<int, PaymentMethod> */
    private function methods(): array
    {
        return [PaymentMethod::Cash, PaymentMethod::Transfer, PaymentMethod::PosTerminal];
    }

    private function methodValues(): array
    {
        return array_map(fn (PaymentMethod $method) => $method->value, $this->methods());
    }

    private function toKobo(string $naira): int
    {
        return trim($naira) === '' ? 0 : (int) round(((float) $naira) * 100);
    }

    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function closePanels(): void
    {
        $this->showCancel = false;
        $this->cancelReason = '';

        $this->showChange = false;
        $this->preview = null;
        $this->newRoomId = '';

        $this->showCheckIn = false;
        $this->identityConfirmed = false;
        $this->checkInRoomId = '';
        $this->depositAmount = '';
        $this->depositMethod = 'cash';
        $this->depositReference = '';
        $this->waiveDeposit = false;
        $this->waiveNote = '';
        $this->earlyFee = '';

        $this->showCheckOut = false;
        $this->settleAmount = '';
        $this->settleMethod = 'cash';
        $this->settleReference = '';
        $this->overrideBalance = false;
        $this->overrideNote = '';
        $this->lateFee = '';

        $this->showMove = false;
        $this->moveRoomId = '';
        $this->moveReason = '';

        $this->resetValidation();
    }

    public function closePanel(): void
    {
        $this->closePanels();
    }

    // ------------------------------------------------------------------ confirm

    public function confirmBooking(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        try {
            $this->actions()->confirm($this->booking, Auth::user());
        } catch (BookingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        session()->flash('status', 'Booking confirmed.');
    }

    // ------------------------------------------------------------------ cancel

    public function openCancel(): void
    {
        $this->authorizeManage();
        $this->closePanels();
        $this->actionError = '';
        $this->showCancel = true;
    }

    public function submitCancel(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        $this->validate(['cancelReason' => ['required', 'string', 'min:3', 'max:255']]);

        try {
            $this->actions()->cancel($this->booking, $this->cancelReason, Auth::user());
        } catch (BookingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        $this->offerFreedRooms();
        $this->closePanels();
        session()->flash('status', 'Booking cancelled.');
    }

    // ------------------------------------------------------------------ no-show

    public function markNoShow(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        try {
            $this->actions()->markNoShow($this->booking, Auth::user());
        } catch (BookingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        session()->flash('status', 'Booking marked as a no-show.');
    }

    // ------------------------------------------------------------------ change dates, guests or room

    public function openChange(): void
    {
        $this->authorizeManage();
        $this->closePanels();
        $this->actionError = '';

        $this->newCheckIn = $this->booking->check_in->toDateString();
        $this->newCheckOut = $this->booking->check_out->toDateString();
        $this->newAdults = (string) $this->booking->adults;
        $this->newChildren = (string) $this->booking->children;
        $this->showChange = true;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['newCheckIn', 'newCheckOut', 'newAdults', 'newChildren'], true)) {
            $this->preview = null;
            $this->newRoomId = '';
        }
    }

    private function changeRules(): array
    {
        $arrivalChanged = $this->newCheckIn !== $this->booking->check_in->toDateString();

        return [
            'newCheckIn' => array_merge(['required', 'date'], $arrivalChanged ? ['after_or_equal:today'] : []),
            'newCheckOut' => ['required', 'date', 'after:newCheckIn'],
            'newAdults' => ['required', 'integer', 'min:1', 'max:20'],
            'newChildren' => ['required', 'integer', 'min:0', 'max:20'],
        ];
    }

    public function previewChange(): void
    {
        $this->authorizeManage();
        $this->actionError = '';
        $this->preview = null;

        $this->validate($this->changeRules());

        try {
            $result = $this->actions()->previewChange(
                $this->booking,
                $this->newCheckIn,
                $this->newCheckOut,
                (int) $this->newAdults,
                (int) $this->newChildren,
            );
        } catch (BookingException|PricingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->preview = [
            'quote' => $result['quote']->toArray(),
            'rooms' => $result['rooms']
                ->map(fn (Room $room) => ['id' => $room->id, 'room_number' => $room->room_number])
                ->all(),
        ];
    }

    public function saveChange(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        $this->validate($this->changeRules());

        $room = null;

        if ($this->newRoomId !== '') {
            $room = Room::find((int) $this->newRoomId);

            if (! $room) {
                $this->actionError = 'That room no longer exists.';

                return;
            }
        }

        try {
            $this->actions()->modify(
                $this->booking,
                $this->newCheckIn,
                $this->newCheckOut,
                (int) $this->newAdults,
                (int) $this->newChildren,
                $room,
                Auth::user(),
            );
        } catch (BookingException|PricingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        $this->offerFreedRooms();
        $this->closePanels();
        session()->flash('status', 'Booking updated.');
    }

    // ------------------------------------------------------------------ check in

    public function openCheckIn(): void
    {
        $this->authorizeManage();
        $this->closePanels();
        $this->actionError = '';

        $due = $this->billing()->depositDue($this->booking);
        $this->depositAmount = $due > 0 ? $this->plain($due / 100) : '';

        $this->showCheckIn = true;
    }

    public function submitCheckIn(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        $this->validate(
            [
                'identityConfirmed' => ['accepted'],
                'checkInRoomId' => ['nullable', 'integer'],
                'depositAmount' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
                'depositMethod' => ['required', Rule::in($this->methodValues())],
                'depositReference' => ['nullable', 'string', 'max:100'],
                'waiveNote' => ['nullable', 'string', 'max:255'],
                'earlyFee' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            ],
            ['identityConfirmed.accepted' => "Confirm that you have checked the guest's identity."],
        );

        $room = null;

        if ($this->checkInRoomId !== '') {
            $room = Room::find((int) $this->checkInRoomId);

            if (! $room) {
                $this->actionError = 'That room no longer exists.';

                return;
            }
        }

        $deposit = null;

        if (! $this->waiveDeposit && $this->toKobo($this->depositAmount) > 0) {
            $deposit = [
                'amount' => $this->toKobo($this->depositAmount),
                'method' => PaymentMethod::from($this->depositMethod),
                'reference' => trim($this->depositReference) !== '' ? trim($this->depositReference) : null,
            ];
        }

        try {
            $this->frontDesk()->checkIn(
                $this->booking,
                true,
                $room,
                Auth::user(),
                deposit: $deposit,
                waiveDeposit: $this->waiveDeposit,
                waiveNote: $this->waiveNote,
                earlyFee: $this->toKobo($this->earlyFee),
            );
        } catch (BookingException|LedgerException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        session()->flash('status', 'Guest checked in. The room charges are on the bill.');

        // Reload the page so the Bill card shows the new lines.
        $this->redirect(route('bookings.show', $this->booking));
    }

    // ------------------------------------------------------------------ check out

    public function openCheckOut(): void
    {
        $this->authorizeManage();
        $this->closePanels();
        $this->actionError = '';

        $folio = $this->primaryFolio();
        $balance = $folio ? $folio->balance() : 0;
        $this->settleAmount = $balance > 0 ? $this->plain($balance / 100) : '';

        $this->showCheckOut = true;
    }

    public function submitCheckOut(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        $this->validate([
            'settleAmount' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'settleMethod' => ['required', Rule::in($this->methodValues())],
            'settleReference' => ['nullable', 'string', 'max:100'],
            'overrideNote' => ['nullable', 'string', 'max:255'],
            'lateFee' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
        ]);

        $payment = null;

        if ($this->toKobo($this->settleAmount) > 0) {
            $payment = [
                'amount' => $this->toKobo($this->settleAmount),
                'method' => PaymentMethod::from($this->settleMethod),
                'reference' => trim($this->settleReference) !== '' ? trim($this->settleReference) : null,
            ];
        }

        try {
            $this->frontDesk()->checkOut(
                $this->booking,
                Auth::user(),
                overrideBalance: $this->overrideBalance,
                overrideNote: $this->overrideNote,
                lateFee: $this->toKobo($this->lateFee),
                payment: $payment,
            );
        } catch (BookingException|LedgerException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        $this->offerFreedRooms();

        session()->flash('status', 'Guest checked out. The room is marked Dirty.');

        $this->redirect(route('bookings.show', $this->booking));
    }

    // ------------------------------------------------------------------ move room

    public function openMove(): void
    {
        $this->authorizeManage();
        $this->closePanels();
        $this->actionError = '';
        $this->showMove = true;
    }

    public function submitMove(): void
    {
        $this->authorizeManage();
        $this->actionError = '';

        $this->validate(
            [
                'moveRoomId' => ['required', 'integer'],
                'moveReason' => ['required', 'string', 'min:3', 'max:255'],
            ],
            [
                'moveRoomId.required' => 'Choose the room to move the guest to.',
                'moveReason.required' => 'Give a reason for the room change.',
            ],
        );

        $room = Room::find((int) $this->moveRoomId);

        if (! $room) {
            $this->actionError = 'That room no longer exists.';

            return;
        }

        try {
            $this->frontDesk()->moveRoom($this->booking, $room, $this->moveReason, Auth::user());
        } catch (BookingException $e) {
            $this->actionError = $e->getMessage();

            return;
        }

        $this->booking->refresh();
        $this->offerFreedRooms();
        $this->closePanels();
        session()->flash('status', 'Room changed.');
    }

    // ------------------------------------------------------------------ waitlist

    /** After a booking is cancelled, moved or ends early, offers the freed room to the next guest on the waitlist. */
    private function offerFreedRooms(): void
    {
        try {
            if ($type = $this->booking->roomType) {
                app(WaitlistService::class)->processRoomType($type);
            }
        } catch (\Throwable $e) {
            report($e); // a waitlist problem must never break the action that was just done
        }
    }

    // ------------------------------------------------------------------ render

    public function render()
    {
        $this->booking->loadMissing(['guest', 'room', 'roomType', 'ratePlan', 'promoCode', 'creator']);

        $status = $this->booking->status;
        $today = now()->toDateString();
        $arrivalReached = $this->booking->check_in->toDateString() <= $today;
        $stayOver = $this->booking->check_out->toDateString() <= $today;

        $canCheckIn = in_array($status, [BookingStatus::Pending, BookingStatus::Confirmed], true) && $arrivalReached && ! $stayOver;
        $canCheckOut = $status === BookingStatus::CheckedIn;
        $canMove = in_array($status, [BookingStatus::Confirmed, BookingStatus::CheckedIn], true) && ! $stayOver;

        $checkInTime = HotelSettings::get('check_in_time');
        $checkOutTime = HotelSettings::get('check_out_time');

        $earlyCheckIn = now()->lt(CarbonImmutable::parse($today . ' ' . $checkInTime));
        $lateCheckOut = now()->gt(CarbonImmutable::parse($this->booking->check_out->toDateString() . ' ' . $checkOutTime));

        $totals = ['charges' => 0, 'credits' => 0, 'payments' => 0, 'balance' => 0];

        if ($this->showCheckOut && ($folio = $this->primaryFolio())) {
            $totals = $folio->totals();
        }

        $history = ActivityLog::query()
            ->where('subject_type', $this->booking->getMorphClass())
            ->where('subject_id', $this->booking->id)
            ->with('user:id,name')
            ->orderByDesc('id')
            ->get();

        return view('livewire.bookings.booking-detail', [
            'canManage' => $this->canManage(),
            'canAdjust' => BillingAccess::canAdjust(),
            'changeable' => in_array($status, [BookingStatus::Pending, BookingStatus::Confirmed], true),
            'arrivalReached' => $arrivalReached,
            'canCheckIn' => $canCheckIn,
            'canCheckOut' => $canCheckOut,
            'canMove' => $canMove,
            'checkInChoices' => $this->showCheckIn && $canCheckIn ? $this->frontDesk()->checkInChoices($this->booking) : collect(),
            'moveChoices' => $this->showMove && $canMove ? $this->frontDesk()->moveChoices($this->booking) : collect(),
            'idOnFile' => GuestAccess::canSeeIdDetails() && filled($this->booking->guest?->id_number),
            'depositDue' => $this->showCheckIn ? $this->billing()->depositDue($this->booking) : 0,
            'totals' => $totals,
            'methods' => $this->methods(),
            'earlyCheckIn' => $earlyCheckIn,
            'lateCheckOut' => $lateCheckOut,
            'checkInTime' => $checkInTime,
            'checkOutTime' => $checkOutTime,
            'terms' => $this->actions()->cancellationTerms($this->booking),
            'history' => $history,
            'symbol' => HotelSettings::get('currency_symbol'),
        ]);
    }
}