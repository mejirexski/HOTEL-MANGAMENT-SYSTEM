<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\RoomStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Support\Billing\FolioService;
use App\Support\Bookings\AvailabilityService;
use App\Support\Bookings\BookingException;
use App\Support\Bookings\BookingService;
use App\Support\Bookings\FrontDeskActions;
use App\Support\HotelSettings;

function fdType(array $overrides = []): RoomType
{
    return RoomType::create(array_merge([
        'name' => 'Deluxe', 'base_price' => 2500000, 'max_adults' => 3,
        'max_children' => 2, 'bed_type' => 'King', 'is_active' => true,
    ], $overrides));
}

function fdRoom(RoomType $type, string $number, string $status = 'available'): Room
{
    return Room::create([
        'room_number' => $number, 'floor' => 1, 'room_type_id' => $type->id, 'status' => $status,
    ]);
}

function fdPlan(): RatePlan
{
    return RatePlan::firstOrCreate(
        ['name' => 'Best Available'],
        ['adjustment_bps' => 0, 'extra_per_night' => 0, 'is_refundable' => true, 'is_active' => true],
    );
}

function fdDay(int $offset): string
{
    return now()->addDays($offset)->toDateString();
}

function fdBook(RoomType $type, string $in, string $out, array $args = []): Booking
{
    return app(BookingService::class)->create(...array_merge([
        'roomType' => $type,
        'ratePlan' => fdPlan(),
        'guest' => Guest::create(['full_name' => 'Test Guest']),
        'checkIn' => $in,
        'checkOut' => $out,
        'adults' => 2,
    ], $args));
}

function fdActions(): FrontDeskActions
{
    return app(FrontDeskActions::class);
}

/** A confirmed booking from today, checked in to $room and with the bill settled. */
function fdInHouse(RoomType $type, Room $room, int $nights = 3): Booking
{
    $booking = fdBook($type, fdDay(0), fdDay($nights), ['status' => BookingStatus::Confirmed, 'room' => $room]);
    $booking = fdActions()->checkIn($booking, true);

    // The room charges are posted at check-in. Settle the bill so the guest can also be checked out.
    $folio = app(FolioService::class)->primaryFolio($booking);
    $balance = $folio->balance();

    if ($balance > 0) {
        app(FolioService::class)->recordPayment($folio, $balance, PaymentMethod::Cash);
    }

    return $booking;
}

beforeEach(function () {
    // These tests are about rooms, not money: no deposit is due at check-in.
    HotelSettings::set('deposit_percent', '0');
});

// ---------------------------------------------------------------- check-in

it('checks in a confirmed booking that arrives today and marks the room occupied', function () {
    $type = fdType();
    $room = fdRoom($type, '101');
    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed]);

    $checkedIn = fdActions()->checkIn($booking, true);

    expect($checkedIn->status)->toBe(BookingStatus::CheckedIn)
        ->and($checkedIn->checked_in_at)->not->toBeNull()
        ->and($room->refresh()->status)->toBe(RoomStatus::Occupied)
        ->and(ActivityLog::where('action', 'booking.checked_in')->count())->toBe(1)
        ->and(ActivityLog::where('action', 'room.status_changed')->count())->toBe(1);
});

it('needs the guest identity to be confirmed before check-in', function () {
    $type = fdType();
    fdRoom($type, '101');
    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed]);

    expect(fn () => fdActions()->checkIn($booking, false))
        ->toThrow(BookingException::class, 'identity');

    expect($booking->refresh()->status)->toBe(BookingStatus::Confirmed);
});

it('confirms a pending booking while checking it in', function () {
    $type = fdType();
    fdRoom($type, '101');
    $booking = fdBook($type, fdDay(0), fdDay(2));

    $checkedIn = fdActions()->checkIn($booking, true);

    expect($checkedIn->status)->toBe(BookingStatus::CheckedIn)
        ->and($checkedIn->confirmed_at)->not->toBeNull()
        ->and($checkedIn->expires_at)->toBeNull()
        ->and(ActivityLog::where('action', 'booking.checked_in')->first()->after['was_pending'])->toBeTrue();
});

it('refuses a check-in before the arrival date, after the stay is over, or for the wrong status', function () {
    $type = fdType();
    foreach (['101', '102', '103'] as $number) {
        fdRoom($type, $number);
    }

    $future = fdBook($type, fdDay(3), fdDay(5), ['status' => BookingStatus::Confirmed]);
    $over = fdBook($type, fdDay(-3), fdDay(0), ['status' => BookingStatus::Confirmed]);
    $cancelled = fdBook($type, fdDay(0), fdDay(2));
    $cancelled->update(['status' => BookingStatus::Cancelled]);

    expect(fn () => fdActions()->checkIn($future, true))->toThrow(BookingException::class, 'arrives on')
        ->and(fn () => fdActions()->checkIn($over, true))->toThrow(BookingException::class, 'already over')
        ->and(fn () => fdActions()->checkIn($cancelled, true))->toThrow(BookingException::class, 'Only a pending or confirmed');
});

it('will not put a guest in a room that is not ready, but accepts another ready room', function () {
    $type = fdType();
    $dirty = fdRoom($type, '101', 'dirty');
    $ready = fdRoom($type, '102');
    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed]);

    expect($booking->room_id)->toBe($dirty->id);

    expect(fn () => fdActions()->checkIn($booking, true))
        ->toThrow(BookingException::class, 'not ready');

    expect(fdActions()->checkInChoices($booking)->pluck('room_number')->all())->toBe(['102']);

    $checkedIn = fdActions()->checkIn($booking, true, $ready);

    expect($checkedIn->room_id)->toBe($ready->id)
        ->and($dirty->refresh()->status)->toBe(RoomStatus::Dirty)
        ->and($ready->refresh()->status)->toBe(RoomStatus::Occupied);
});

it('refuses a check-in room that is taken or of a different room type', function () {
    $type = fdType();
    $suite = fdType(['name' => 'Suite']);
    $first = fdRoom($type, '101');
    $second = fdRoom($type, '102');
    $suiteRoom = fdRoom($suite, '201');

    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed, 'room' => $first]);
    fdBook($type, fdDay(0), fdDay(2), ['room' => $second]);

    expect(fn () => fdActions()->checkIn($booking, true, $second))
        ->toThrow(BookingException::class, 'not free')
        ->and(fn () => fdActions()->checkIn($booking, true, $suiteRoom))
        ->toThrow(BookingException::class, 'booked room type');
});

it('notes an early check-in by the time of day', function (int $hour, bool $early) {
    $type = fdType();
    fdRoom($type, '101');
    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed]);

    $this->travelTo(now()->setTime($hour, 0));

    fdActions()->checkIn($booking, true);

    expect(ActivityLog::where('action', 'booking.checked_in')->first()->after['early_check_in'])->toBe($early);
})->with([
    'before the check-in time' => [8, true],
    'after the check-in time' => [16, false],
]);

// ---------------------------------------------------------------- check-out

it('checks a guest out, marks the room dirty, frees the remaining nights and notes an early departure', function () {
    $type = fdType();
    $room = fdRoom($type, '101');
    $booking = fdInHouse($type, $room, 3);

    $out = fdActions()->checkOut($booking);

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and($out->checked_out_at)->not->toBeNull()
        ->and($room->refresh()->status)->toBe(RoomStatus::Dirty)
        ->and(ActivityLog::where('action', 'booking.checked_out')->first()->after['early_departure'])->toBeTrue()
        ->and(app(AvailabilityService::class)->freeRooms($type, fdDay(1), fdDay(3))->count())->toBe(1);
});

it('only checks out a guest who is checked in', function () {
    $type = fdType();
    fdRoom($type, '101');
    $booking = fdBook($type, fdDay(0), fdDay(2), ['status' => BookingStatus::Confirmed]);

    expect(fn () => fdActions()->checkOut($booking))
        ->toThrow(BookingException::class, 'Only a guest who is checked in');
});

it('notes a late check-out by the time of day on the departure date', function (int $hour, bool $late) {
    $type = fdType();
    $room = fdRoom($type, '101', 'occupied');
    $booking = fdBook($type, fdDay(-2), fdDay(0), ['status' => BookingStatus::Confirmed, 'room' => $room]);
    $booking->update(['status' => BookingStatus::CheckedIn]);

    $this->travelTo(now()->setTime($hour, 0));

    fdActions()->checkOut($booking);

    $log = ActivityLog::where('action', 'booking.checked_out')->first()->after;

    expect($log['late_check_out'])->toBe($late)
        ->and($log['early_departure'])->toBeFalse();
})->with([
    'before the check-out time' => [10, false],
    'after the check-out time' => [15, true],
]);

// ---------------------------------------------------------------- room moves and upgrades

it('moves a guest who is checked in to another ready room', function () {
    $type = fdType();
    $old = fdRoom($type, '101');
    $new = fdRoom($type, '102');
    $booking = fdInHouse($type, $old);

    $moved = fdActions()->moveRoom($booking, $new, 'Air conditioning fault');

    expect($moved->room_id)->toBe($new->id)
        ->and($old->refresh()->status)->toBe(RoomStatus::Dirty)
        ->and($new->refresh()->status)->toBe(RoomStatus::Occupied)
        ->and(ActivityLog::where('action', 'booking.room_moved')->first()->after['reason'])->toBe('Air conditioning fault');
});

it('refuses a room move without a reason, to the same room, to a room not ready or to a taken room', function () {
    $type = fdType();
    $current = fdRoom($type, '101');
    $ready = fdRoom($type, '102');
    $dirty = fdRoom($type, '103', 'dirty');
    $taken = fdRoom($type, '104');

    $booking = fdInHouse($type, $current);
    fdBook($type, fdDay(1), fdDay(2), ['room' => $taken]);

    expect(fn () => fdActions()->moveRoom($booking, $ready, '  '))->toThrow(BookingException::class, 'reason')
        ->and(fn () => fdActions()->moveRoom($booking, $current, 'Noise'))->toThrow(BookingException::class, 'already in that room')
        ->and(fn () => fdActions()->moveRoom($booking, $dirty, 'Noise'))->toThrow(BookingException::class, 'not ready')
        ->and(fn () => fdActions()->moveRoom($booking, $taken, 'Noise'))->toThrow(BookingException::class, 'not free');

    expect($booking->refresh()->room_id)->toBe($current->id);
});

it('upgrades a guest to a different room type without changing the price', function () {
    $type = fdType();
    $suite = fdType(['name' => 'Suite']);
    $standard = fdRoom($type, '101');
    $suiteRoom = fdRoom($suite, '201');

    $booking = fdInHouse($type, $standard);
    $total = $booking->total;

    $moved = fdActions()->moveRoom($booking, $suiteRoom, 'Complimentary upgrade');

    expect($moved->room_type_id)->toBe($suite->id)
        ->and($moved->total)->toBe($total)
        ->and(ActivityLog::where('action', 'booking.room_moved')->first()->after['type_changed'])->toBeTrue();
});

it('moves a confirmed booking that has not arrived without touching room status, and refuses other statuses', function () {
    $type = fdType();
    $first = fdRoom($type, '101');
    $second = fdRoom($type, '102');

    $future = fdBook($type, fdDay(5), fdDay(7), ['status' => BookingStatus::Confirmed, 'room' => $first]);

    $moved = fdActions()->moveRoom($future, $second, 'Guest asked for a quieter room');

    expect($moved->room_id)->toBe($second->id)
        ->and($first->refresh()->status)->toBe(RoomStatus::Available)
        ->and($second->refresh()->status)->toBe(RoomStatus::Available);

    $pending = fdBook($type, fdDay(10), fdDay(12), ['room' => $first]);

    expect(fn () => fdActions()->moveRoom($pending, $second, 'Noise'))
        ->toThrow(BookingException::class, 'Only a confirmed booking');
});

it('lists only the rooms a guest in the house can really be moved to', function () {
    $type = fdType();
    $suite = fdType(['name' => 'Suite']);
    $current = fdRoom($type, '101');
    fdRoom($type, '102');
    fdRoom($type, '103', 'dirty');
    fdRoom($type, '104', 'occupied');
    fdRoom($suite, '201');

    $booking = fdInHouse($type, $current);

    expect(fdActions()->moveChoices($booking)->pluck('room_number')->sort()->values()->all())
        ->toBe(['102', '201']);
});

it('has nothing to move on the departure day', function () {
    $type = fdType();
    $first = fdRoom($type, '101');
    $second = fdRoom($type, '102');

    $booking = fdBook($type, fdDay(-2), fdDay(0), ['status' => BookingStatus::Confirmed, 'room' => $first]);
    $booking->update(['status' => BookingStatus::CheckedIn]);

    expect(fdActions()->moveChoices($booking)->isEmpty())->toBeTrue()
        ->and(fn () => fdActions()->moveRoom($booking, $second, 'Noise'))
        ->toThrow(BookingException::class, 'no nights left');
});