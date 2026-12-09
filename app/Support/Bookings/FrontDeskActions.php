<?php

namespace App\Support\Bookings;

use App\Enums\BookingStatus;
use App\Enums\Outlet;
use App\Enums\RoomStatus;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\Billing\BillingAccess;
use App\Support\Billing\FolioService;
use App\Support\HotelSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FrontDeskActions
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly FolioService $billing,
    ) {
    }

    // ------------------------------------------------------------------ check-in

    /** Rooms of the booked type that are free for the stay and ready for a guest right now. */
    public function checkInChoices(Booking $booking): Collection
    {
        $type = RoomType::withTrashed()->find($booking->room_type_id);

        if (! $type) {
            return collect();
        }

        return $this->availability
            ->freeRooms($type, $booking->check_in->toDateString(), $booking->check_out->toDateString(), $booking->id)
            ->filter(fn (Room $room) => $room->status === RoomStatus::Available)
            ->values();
    }

    /**
     * @param  array{amount: int, method: \App\Enums\PaymentMethod, reference?: ?string}|null  $deposit  money handed over now, in kobo
     */
    public function checkIn(
        Booking $booking,
        bool $identityConfirmed,
        ?Room $room = null,
        ?User $actor = null,
        ?array $deposit = null,
        bool $waiveDeposit = false,
        ?string $waiveNote = null,
        int $earlyFee = 0,
    ): Booking {
        if (! $identityConfirmed) {
            throw new BookingException("Confirm the guest's identity before checking in.");
        }

        if ($earlyFee < 0) {
            throw new BookingException('A fee cannot be negative.');
        }

        return DB::transaction(function () use ($booking, $room, $actor, $deposit, $waiveDeposit, $waiveNote, $earlyFee) {
            [$type, $locked] = $this->lockBooking($booking);

            if (! in_array($locked->status, [BookingStatus::Pending, BookingStatus::Confirmed], true)) {
                throw new BookingException('Only a pending or confirmed booking can be checked in.');
            }

            $today = now()->toDateString();

            if ($locked->check_in->toDateString() > $today) {
                throw new BookingException(
                    'This booking arrives on ' . $locked->check_in->format('d M Y')
                    . '. Change the dates first if the guest is arriving early.'
                );
            }

            if ($locked->check_out->toDateString() <= $today) {
                throw new BookingException('The stay for this booking is already over.');
            }

            $in = $locked->check_in->toDateString();
            $out = $locked->check_out->toDateString();

            $target = Room::query()->find($room?->id ?? $locked->room_id);

            if (! $target) {
                throw new BookingException('That room no longer exists.');
            }
            if ($target->room_type_id !== $type->id) {
                throw new BookingException('Check-in rooms must be of the booked room type. Use "Move room" for an upgrade.');
            }
            if (! $this->availability->isRoomFree($target, $in, $out, $locked->id)) {
                throw new BookingException("Room {$target->room_number} is not free for this stay.");
            }
            if ($target->status !== RoomStatus::Available) {
                throw new BookingException(
                    "Room {$target->room_number} is {$target->status->label()} and not ready for a guest. Choose another room."
                );
            }

            // Deposit: record what was handed over now, then see what is still due.
            $depositTaken = 0;

            if ($deposit !== null && (int) ($deposit['amount'] ?? 0) > 0) {
                $folio = $this->billing->primaryFolio($locked, $actor);

                $this->billing->recordPayment(
                    $folio,
                    (int) $deposit['amount'],
                    $deposit['method'],
                    $deposit['reference'] ?? null,
                    true,
                    null,
                    $actor,
                );

                $depositTaken = (int) $deposit['amount'];
            }

            $due = $this->billing->depositDue($locked);
            $waived = false;
            $waiveReason = null;

            if ($due > 0) {
                if (! $waiveDeposit) {
                    throw new BookingException(
                        'A deposit of ' . $this->money($due) . ' is still due. Take the deposit, or ask a manager to check the guest in without it.'
                    );
                }
                if (! BillingAccess::canAdjust($actor)) {
                    throw new BookingException('Only a manager can check a guest in without the deposit.');
                }

                $waiveReason = trim((string) $waiveNote);

                if (mb_strlen($waiveReason) < 3) {
                    throw new BookingException('A note is required to check a guest in without the deposit.');
                }

                $waived = true;
            }

            $before = ['status' => $locked->status->value, 'room_id' => $locked->room_id];
            $wasPending = $locked->status === BookingStatus::Pending;
            $early = now()->lt(CarbonImmutable::parse($today . ' ' . HotelSettings::get('check_in_time')));

            $locked->update([
                'status' => BookingStatus::CheckedIn,
                'room_id' => $target->id,
                'checked_in_at' => now(),
                'confirmed_at' => $locked->confirmed_at ?? now(),
                'expires_at' => null,
            ]);

            $this->setRoomStatus($target, RoomStatus::Occupied, 'Guest checked in', $actor);

            // The whole stay goes onto the bill now, one line per night.
            $this->billing->ensureRoomCharges($locked, $actor);

            if ($earlyFee > 0) {
                $this->billing->postCharge(
                    $this->billing->primaryFolio($locked, $actor),
                    Outlet::Rooms,
                    'Early check-in fee',
                    $earlyFee,
                    1,
                    null,
                    $locked->reference,
                    $actor,
                );
            }

            AuditLog::record('booking.checked_in', $locked, $before, [
                'status' => BookingStatus::CheckedIn->value,
                'room_id' => $target->id,
                'identity_confirmed' => true,
                'early_check_in' => $early,
                'was_pending' => $wasPending,
                'deposit_taken' => $depositTaken,
                'deposit_waived' => $waived,
                'waive_note' => $waiveReason,
                'early_check_in_fee' => $earlyFee,
            ], $actor);

            return $locked;
        });
    }

    // ------------------------------------------------------------------ check-out

    /**
     * Checks a guest out. The bill must be settled, unless a manager approves with a note.
     *
     * @param  array{amount: int, method: \App\Enums\PaymentMethod, reference?: ?string}|null  $payment  money received now, in kobo
     */
    public function checkOut(
        Booking $booking,
        ?User $actor = null,
        bool $overrideBalance = false,
        ?string $overrideNote = null,
        int $lateFee = 0,
        ?array $payment = null,
    ): Booking {
        if ($lateFee < 0) {
            throw new BookingException('A fee cannot be negative.');
        }

        return DB::transaction(function () use ($booking, $actor, $overrideBalance, $overrideNote, $lateFee, $payment) {
            $locked = $this->lockBookingOnly($booking);

            if ($locked->status !== BookingStatus::CheckedIn) {
                throw new BookingException('Only a guest who is checked in can be checked out.');
            }

            $folio = Folio::query()->where('booking_id', $locked->id)->where('is_primary', true)->first();

            if (! $folio && ($lateFee > 0 || $payment !== null)) {
                $folio = $this->billing->primaryFolio($locked, $actor);
            }

            if ($lateFee > 0) {
                $this->billing->postCharge($folio, Outlet::Rooms, 'Late check-out fee', $lateFee, 1, null, $locked->reference, $actor);
            }

            if ($payment !== null && (int) ($payment['amount'] ?? 0) > 0) {
                $this->billing->recordPayment(
                    $folio,
                    (int) $payment['amount'],
                    $payment['method'],
                    $payment['reference'] ?? null,
                    false,
                    null,
                    $actor,
                );
            }

            $balance = $folio ? $folio->balance() : 0;
            $overrideReason = null;

            if ($balance !== 0) {
                if (! $overrideBalance) {
                    throw new BookingException(
                        $balance > 0
                            ? 'The bill is not settled: ' . $this->money($balance) . ' is still owed by the guest. Take the payment, or ask a manager to approve the check-out.'
                            : 'The bill is not settled: ' . $this->money($balance) . ' is owed back to the guest. Refund or adjust it first, or ask a manager to approve the check-out.'
                    );
                }
                if (! BillingAccess::canAdjust($actor)) {
                    throw new BookingException('Only a manager can check a guest out with an unsettled bill.');
                }

                $overrideReason = trim((string) $overrideNote);

                if (mb_strlen($overrideReason) < 3) {
                    throw new BookingException('A note is required to check a guest out with an unsettled bill.');
                }
            }

            $departure = $locked->check_out->toDateString();
            $early = now()->toDateString() < $departure;
            $late = now()->gt(CarbonImmutable::parse($departure . ' ' . HotelSettings::get('check_out_time')));

            $locked->update([
                'status' => BookingStatus::CheckedOut,
                'checked_out_at' => now(),
            ]);

            if ($room = Room::query()->find($locked->room_id)) {
                $this->setRoomStatus($room, RoomStatus::Dirty, 'Guest checked out', $actor);
            }

            // A settled bill is closed. One approved with a balance stays open so the money can still be collected.
            if ($folio && $balance === 0) {
                $this->billing->close($folio, false, $actor);
            }

            AuditLog::record(
                'booking.checked_out',
                $locked,
                ['status' => BookingStatus::CheckedIn->value],
                [
                    'status' => BookingStatus::CheckedOut->value,
                    'early_departure' => $early,
                    'late_check_out' => $late,
                    'late_check_out_fee' => $lateFee,
                    'balance' => $balance,
                    'balance_override' => $balance !== 0,
                    'override_note' => $overrideReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    // ------------------------------------------------------------------ room moves and upgrades

    /** Rooms (of any type) this booking could move to for the rest of the stay. */
    public function moveChoices(Booking $booking): Collection
    {
        $inHouse = $booking->status === BookingStatus::CheckedIn;
        $from = $inHouse ? now()->toDateString() : $booking->check_in->toDateString();
        $to = $booking->check_out->toDateString();

        if ($from >= $to) {
            return collect();
        }

        return RoomType::query()->where('is_active', true)->orderBy('name')->get()
            ->flatMap(fn (RoomType $type) => $this->availability->freeRooms($type, $from, $to, $booking->id)->load('roomType'))
            ->reject(fn (Room $room) => $room->id === $booking->room_id)
            ->when($inHouse, fn (Collection $rooms) => $rooms->filter(fn (Room $room) => $room->status === RoomStatus::Available))
            ->values();
    }

    public function moveRoom(Booking $booking, Room $newRoom, string $reason, ?User $actor = null): Booking
    {
        $reason = mb_substr(trim($reason), 0, 255);

        if ($reason === '') {
            throw new BookingException('A reason for the room change is required.');
        }

        return DB::transaction(function () use ($booking, $newRoom, $reason, $actor) {
            // Lock the room types involved lowest id first, so two moves can never deadlock.
            $typeIds = collect([$booking->room_type_id, $newRoom->room_type_id])->unique()->sort()->values();

            foreach ($typeIds as $typeId) {
                RoomType::withTrashed()->whereKey($typeId)->lockForUpdate()->first();
            }

            $locked = $this->lockBookingOnly($booking);

            if (! in_array($locked->status, [BookingStatus::Confirmed, BookingStatus::CheckedIn], true)) {
                throw new BookingException('Only a confirmed booking or a guest who is checked in can be moved.');
            }

            $target = Room::query()->find($newRoom->id);

            if (! $target) {
                throw new BookingException('That room no longer exists.');
            }
            if ($target->id === $locked->room_id) {
                throw new BookingException('The guest is already in that room.');
            }

            $inHouse = $locked->status === BookingStatus::CheckedIn;
            $from = $inHouse ? now()->toDateString() : $locked->check_in->toDateString();
            $to = $locked->check_out->toDateString();

            if ($from >= $to) {
                throw new BookingException('There are no nights left to move.');
            }
            if (! $this->availability->isRoomFree($target, $from, $to, $locked->id)) {
                throw new BookingException("Room {$target->room_number} is not free for the rest of the stay.");
            }
            if ($inHouse && $target->status !== RoomStatus::Available) {
                throw new BookingException(
                    "Room {$target->room_number} is {$target->status->label()} and not ready for a guest."
                );
            }

            $oldRoom = Room::query()->find($locked->room_id);
            $typeChanged = $target->room_type_id !== $locked->room_type_id;
            $before = ['room_id' => $locked->room_id, 'room_type_id' => $locked->room_type_id];

            $locked->update([
                'room_id' => $target->id,
                'room_type_id' => $target->room_type_id,
            ]);

            if ($inHouse) {
                if ($oldRoom) {
                    $this->setRoomStatus($oldRoom, RoomStatus::Dirty, 'Guest moved to another room', $actor);
                }

                $this->setRoomStatus($target, RoomStatus::Occupied, 'Guest moved in', $actor);
            }

            // A paid upgrade will post its charge to the bill. For now the price is unchanged.
            AuditLog::record('booking.room_moved', $locked, $before, [
                'room_id' => $target->id,
                'room_type_id' => $target->room_type_id,
                'reason' => $reason,
                'type_changed' => $typeChanged,
                'price_unchanged' => true,
            ], $actor);

            return $locked;
        });
    }

    // ------------------------------------------------------------------ helpers

    private function money(int $kobo): string
    {
        return HotelSettings::get('currency_symbol') . number_format(abs($kobo) / 100, 2);
    }

    private function setRoomStatus(Room $room, RoomStatus $to, string $reason, ?User $actor): void
    {
        $from = $room->status;

        if ($from === $to) {
            return;
        }

        $room->update(['status' => $to]);

        AuditLog::record(
            'room.status_changed',
            $room,
            ['status' => $from->value],
            ['status' => $to->value, 'reason' => $reason],
            $actor,
        );
    }

    /** @return array{0: RoomType, 1: Booking} */
    private function lockBooking(Booking $booking): array
    {
        // Same lock order as the booking service: the room type first, then the booking.
        $type = RoomType::withTrashed()->whereKey($booking->room_type_id)->lockForUpdate()->first();
        $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->first();

        if (! $type || ! $locked) {
            throw new BookingException('This booking no longer exists.');
        }

        return [$type, $locked];
    }

    private function lockBookingOnly(Booking $booking): Booking
    {
        $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->first();

        if (! $locked) {
            throw new BookingException('This booking no longer exists.');
        }

        return $locked;
    }
}