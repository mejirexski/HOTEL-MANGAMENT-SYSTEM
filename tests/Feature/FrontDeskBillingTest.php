<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Enums\RoomStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Guest;
use App\Models\Payment;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Billing\FolioService;
use App\Support\Bookings\BookingException;
use App\Support\Bookings\BookingService;
use App\Support\Bookings\FrontDeskActions;
use App\Support\HotelSettings;

function fbDesk(): FrontDeskActions
{
    return app(FrontDeskActions::class);
}

/** A confirmed two-night booking that arrives today, at N25,000 a night. */
function fbStay(array $args = []): Booking
{
    $type = RoomType::firstOrCreate(
        ['name' => 'Deluxe'],
        ['base_price' => 2500000, 'max_adults' => 3, 'max_children' => 2, 'bed_type' => 'King', 'is_active' => true],
    );
    $room = Room::create(['room_number' => 'S' . uniqid(), 'floor' => 1, 'room_type_id' => $type->id]);
    $plan = RatePlan::firstOrCreate(
        ['name' => 'Best Available'],
        ['adjustment_bps' => 0, 'extra_per_night' => 0, 'is_refundable' => true, 'is_active' => true],
    );

    return app(BookingService::class)->create(...array_merge([
        'roomType' => $type,
        'room' => $room,
        'ratePlan' => $plan,
        'guest' => Guest::create(['full_name' => 'Test Guest']),
        'checkIn' => now()->toDateString(),
        'checkOut' => now()->addDays(2)->toDateString(),
        'adults' => 2,
        'status' => BookingStatus::Confirmed,
    ], $args));
}

function fbCheckedIn(): Booking
{
    return fbDesk()->checkIn(fbStay(), true);
}

function fbFolio(Booking $booking): Folio
{
    return Folio::where('booking_id', $booking->id)->firstOrFail();
}

function fbUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

beforeEach(function () {
    HotelSettings::set('tax_rate', '7.5');
    HotelSettings::set('tax_included', '0');
    HotelSettings::set('service_charge_rate', '0');
    HotelSettings::set('service_charge_included', '0');
    HotelSettings::set('deposit_percent', '0');
});

// ---------------------------------------------------------------- check-in

it('posts the whole stay to the bill at check-in', function () {
    $booking = fbCheckedIn();
    $folio = fbFolio($booking);

    expect(FolioItem::where('folio_id', $folio->id)->where('line_type', 'night')->count())->toBe(2)
        ->and($folio->balance())->toBe($booking->total)
        ->and($booking->total)->toBe(5375000);
});

it('refuses check-in while a deposit is still due, and records nothing', function () {
    HotelSettings::set('deposit_percent', '30');
    $booking = fbStay();

    expect($booking->deposit_required)->toBeGreaterThan(0);

    expect(fn () => fbDesk()->checkIn($booking, true))
        ->toThrow(BookingException::class, 'deposit');

    expect($booking->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and(FolioItem::count())->toBe(0);
});

it('takes the deposit while checking in', function () {
    HotelSettings::set('deposit_percent', '30');
    $booking = fbStay();
    $due = $booking->deposit_required;

    $checkedIn = fbDesk()->checkIn($booking, true, deposit: [
        'amount' => $due, 'method' => PaymentMethod::Transfer, 'reference' => 'TRF-1',
    ]);

    $payment = Payment::first();

    expect($checkedIn->status)->toBe(BookingStatus::CheckedIn)
        ->and($payment->type)->toBe(PaymentType::Deposit)
        ->and($payment->amount)->toBe($due)
        ->and($payment->reference)->toBe('TRF-1')
        ->and(app(FolioService::class)->depositDue($checkedIn))->toBe(0)
        ->and(fbFolio($checkedIn)->balance())->toBe($checkedIn->total - $due);
});

it('refuses a part deposit and records nothing', function () {
    HotelSettings::set('deposit_percent', '30');
    $booking = fbStay();

    expect(fn () => fbDesk()->checkIn($booking, true, deposit: [
        'amount' => $booking->deposit_required - 1, 'method' => PaymentMethod::Cash,
    ]))->toThrow(BookingException::class, 'deposit');

    expect(Payment::count())->toBe(0)
        ->and($booking->refresh()->status)->toBe(BookingStatus::Confirmed);
});

it('lets only a manager check a guest in without the deposit, and only with a note', function () {
    HotelSettings::set('deposit_percent', '30');
    $booking = fbStay();
    $receptionist = fbUser('receptionist');
    $owner = fbUser('owner');

    expect(fn () => fbDesk()->checkIn($booking, true, null, $receptionist, waiveDeposit: true, waiveNote: 'Regular guest'))
        ->toThrow(BookingException::class, 'manager')
        ->and(fn () => fbDesk()->checkIn($booking, true, null, $owner, waiveDeposit: true, waiveNote: ' '))
        ->toThrow(BookingException::class, 'note');

    $checkedIn = fbDesk()->checkIn($booking, true, null, $owner, waiveDeposit: true, waiveNote: 'Regular guest');
    $audit = ActivityLog::where('action', 'booking.checked_in')->first()->after;

    expect($checkedIn->status)->toBe(BookingStatus::CheckedIn)
        ->and($audit['deposit_waived'])->toBeTrue()
        ->and($audit['waive_note'])->toBe('Regular guest');
});

it('adds an early check-in fee to the bill', function () {
    $booking = fbStay();

    $this->travelTo(now()->setTime(8, 0));

    $checkedIn = fbDesk()->checkIn($booking, true, earlyFee: 500000);

    expect(FolioItem::where('description', 'Early check-in fee')->first()->amount)->toBe(500000)
        ->and(fbFolio($checkedIn)->balance())->toBe($checkedIn->total + 500000)
        ->and(ActivityLog::where('action', 'booking.checked_in')->first()->after['early_check_in_fee'])->toBe(500000);
});

// ---------------------------------------------------------------- check-out

it('refuses check-out while the bill is not settled', function () {
    $booking = fbCheckedIn();

    expect(fn () => fbDesk()->checkOut($booking))
        ->toThrow(BookingException::class, 'not settled');

    expect($booking->refresh()->status)->toBe(BookingStatus::CheckedIn)
        ->and(Room::find($booking->room_id)->status)->toBe(RoomStatus::Occupied);
});

it('checks out a settled bill and closes it', function () {
    $booking = fbCheckedIn();

    app(FolioService::class)->recordPayment(fbFolio($booking), $booking->total, PaymentMethod::Cash);

    $out = fbDesk()->checkOut($booking);

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and(fbFolio($booking)->status)->toBe(Folio::CLOSED)
        ->and(Room::find($booking->room_id)->status)->toBe(RoomStatus::Dirty);
});

it('takes the final payment as part of the check-out', function () {
    $booking = fbCheckedIn();

    $out = fbDesk()->checkOut($booking, payment: ['amount' => $booking->total, 'method' => PaymentMethod::PosTerminal, 'reference' => 'POS-77']);

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and(Payment::count())->toBe(1)
        ->and(Payment::first()->reference)->toBe('POS-77')
        ->and(fbFolio($booking)->status)->toBe(Folio::CLOSED);
});

it('records nothing when the payment at check-out does not settle the bill', function () {
    $booking = fbCheckedIn();

    expect(fn () => fbDesk()->checkOut($booking, payment: ['amount' => $booking->total - 100, 'method' => PaymentMethod::Cash]))
        ->toThrow(BookingException::class, 'not settled');

    expect(Payment::count())->toBe(0)
        ->and($booking->refresh()->status)->toBe(BookingStatus::CheckedIn);
});

it('lets only a manager check a guest out with an unsettled bill, only with a note, and leaves the bill open', function () {
    $booking = fbCheckedIn();
    $receptionist = fbUser('receptionist');
    $owner = fbUser('owner');

    expect(fn () => fbDesk()->checkOut($booking, $receptionist, overrideBalance: true, overrideNote: 'Company pays'))
        ->toThrow(BookingException::class, 'manager')
        ->and(fn () => fbDesk()->checkOut($booking, $owner, overrideBalance: true, overrideNote: ' '))
        ->toThrow(BookingException::class, 'note');

    $out = fbDesk()->checkOut($booking, $owner, overrideBalance: true, overrideNote: 'Company pays');
    $audit = ActivityLog::where('action', 'booking.checked_out')->first()->after;

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and(fbFolio($booking)->status)->toBe(Folio::OPEN)
        ->and(fbFolio($booking)->balance())->toBe($booking->total)
        ->and($audit['balance_override'])->toBeTrue()
        ->and($audit['override_note'])->toBe('Company pays');
});

it('adds a late check-out fee and needs it paid before the guest leaves', function () {
    $booking = fbCheckedIn();

    app(FolioService::class)->recordPayment(fbFolio($booking), $booking->total, PaymentMethod::Cash);

    expect(fn () => fbDesk()->checkOut($booking, lateFee: 300000))
        ->toThrow(BookingException::class, 'not settled');

    $out = fbDesk()->checkOut($booking, lateFee: 300000, payment: ['amount' => 300000, 'method' => PaymentMethod::Cash]);

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and(FolioItem::where('description', 'Late check-out fee')->first()->amount)->toBe(300000)
        ->and((int) Payment::sum('amount'))->toBe($booking->total + 300000)
        ->and(fbFolio($booking)->status)->toBe(Folio::CLOSED);
});

it('treats a guest who has overpaid as an unsettled bill too', function () {
    $booking = fbCheckedIn();
    $owner = fbUser('owner');

    app(FolioService::class)->recordPayment(fbFolio($booking), $booking->total + 50000, PaymentMethod::Cash);

    expect(fn () => fbDesk()->checkOut($booking))
        ->toThrow(BookingException::class, 'owed back');

    $out = fbDesk()->checkOut($booking, $owner, overrideBalance: true, overrideNote: 'Refund next week');

    expect($out->status)->toBe(BookingStatus::CheckedOut)
        ->and(fbFolio($booking)->balance())->toBe(-50000)
        ->and(fbFolio($booking)->status)->toBe(Folio::OPEN);
});