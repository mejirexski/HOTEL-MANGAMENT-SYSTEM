<?php

use App\Enums\Outlet;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Guest;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Billing\FolioService;
use App\Support\Billing\LedgerException;
use App\Support\Bookings\BookingService;
use App\Support\HotelSettings;

function blService(): FolioService
{
    return app(FolioService::class);
}

/** A two-night booking, 10 days from now, at N25,000 a night. */
function blBook(array $args = []): Booking
{
    $type = $args['roomType'] ?? RoomType::firstOrCreate(
        ['name' => 'Deluxe'],
        ['base_price' => 2500000, 'max_adults' => 3, 'max_children' => 2, 'bed_type' => 'King', 'is_active' => true],
    );
    $room = $args['room'] ?? Room::create(['room_number' => 'B' . uniqid(), 'floor' => 1, 'room_type_id' => $type->id]);
    $plan = RatePlan::firstOrCreate(
        ['name' => 'Best Available'],
        ['adjustment_bps' => 0, 'extra_per_night' => 0, 'is_refundable' => true, 'is_active' => true],
    );

    return app(BookingService::class)->create(...array_merge([
        'roomType' => $type,
        'room' => $room,
        'ratePlan' => $plan,
        'guest' => Guest::create(['full_name' => 'Test Guest']),
        'checkIn' => now()->addDays(10)->toDateString(),
        'checkOut' => now()->addDays(12)->toDateString(),
        'adults' => 2,
    ], $args));
}

function blFolio(): Folio
{
    return blService()->primaryFolio(blBook());
}

beforeEach(function () {
    HotelSettings::set('tax_rate', '7.5');
    HotelSettings::set('tax_included', '0');
    HotelSettings::set('service_charge_rate', '0');
    HotelSettings::set('service_charge_included', '0');
    HotelSettings::set('deposit_percent', '30');
});

it('opens one primary folio per booking', function () {
    $booking = blBook();

    $first = blService()->primaryFolio($booking);
    $second = blService()->primaryFolio($booking);

    expect($second->id)->toBe($first->id)
        ->and($first->is_primary)->toBeTrue()
        ->and($first->status)->toBe(Folio::OPEN)
        ->and($first->guest_id)->toBe($booking->guest_id)
        ->and(Folio::count())->toBe(1)
        ->and(ActivityLog::where('action', 'folio.opened')->count())->toBe(1);
});

it('keeps the balance as charges minus credits minus payments', function () {
    $folio = blFolio();

    $charge = blService()->postCharge($folio, Outlet::Bar, 'Drinks', 150000, 2);
    $credit = blService()->postCredit($folio, 'Goodwill', 50000, 'Slow service');
    blService()->recordPayment($folio, 100000, PaymentMethod::Cash);

    expect($charge->amount)->toBe(300000)
        ->and($credit->amount)->toBe(-50000)
        ->and($folio->totals())->toBe(['charges' => 300000, 'credits' => 50000, 'payments' => 100000, 'balance' => 150000]);
});

it('refuses charges and credits that make no sense', function () {
    $folio = blFolio();

    expect(fn () => blService()->postCharge($folio, Outlet::Bar, '  ', 1000))
        ->toThrow(LedgerException::class, 'description')
        ->and(fn () => blService()->postCharge($folio, Outlet::Bar, 'Drinks', 0))
        ->toThrow(LedgerException::class, 'more than zero')
        ->and(fn () => blService()->postCharge($folio, Outlet::Bar, 'Drinks', 1000, 0))
        ->toThrow(LedgerException::class, 'Quantity')
        ->and(fn () => blService()->postCredit($folio, 'Goodwill', 1000, ' '))
        ->toThrow(LedgerException::class, 'reason')
        ->and(fn () => blService()->postCredit($folio, 'Goodwill', 0, 'Slow service'))
        ->toThrow(LedgerException::class, 'more than zero');

    expect(FolioItem::count())->toBe(0);
});

it('fixes a mistake with an opposite entry, and only once', function () {
    $folio = blFolio();
    $charge = blService()->postCharge($folio, Outlet::Bar, 'Drinks', 100000);

    expect(fn () => blService()->reverseItem($charge, ' '))->toThrow(LedgerException::class, 'reason');

    $reversal = blService()->reverseItem($charge, 'Posted to the wrong guest');

    expect($reversal->amount)->toBe(-100000)
        ->and($reversal->reverses_item_id)->toBe($charge->id)
        ->and($folio->balance())->toBe(0)
        ->and(FolioItem::count())->toBe(2);

    expect(fn () => blService()->reverseItem($charge, 'Again'))
        ->toThrow(LedgerException::class, 'already been reversed')
        ->and(fn () => blService()->reverseItem($reversal, 'Undo'))
        ->toThrow(LedgerException::class, 'cannot be reversed');
});

it('records payments and deposits by method and who received them', function () {
    $actor = User::factory()->create();
    $folio = blFolio();

    $cash = blService()->recordPayment($folio, 50000, PaymentMethod::Cash, reference: 'RCPT-1', actor: $actor);
    $deposit = blService()->recordPayment($folio, 100000, PaymentMethod::Transfer, reference: 'TRF-77', isDeposit: true);

    expect($cash->type)->toBe(PaymentType::Payment)
        ->and($cash->method)->toBe(PaymentMethod::Cash)
        ->and($cash->received_by)->toBe($actor->id)
        ->and($deposit->type)->toBe(PaymentType::Deposit)
        ->and($deposit->reference)->toBe('TRF-77')
        ->and($folio->totals()['payments'])->toBe(150000)
        ->and($folio->balance())->toBe(-150000)
        ->and(ActivityLog::where('action', 'payment.recorded')->count())->toBe(2);

    expect(fn () => blService()->recordPayment($folio, 0, PaymentMethod::Cash))
        ->toThrow(LedgerException::class, 'more than zero')
        ->and(fn () => blService()->recordPayment($folio, -500, PaymentMethod::Cash))
        ->toThrow(LedgerException::class, 'more than zero');
});

it('reverses a wrongly recorded payment with an opposite entry, once', function () {
    $folio = blFolio();
    $payment = blService()->recordPayment($folio, 100000, PaymentMethod::Cash, reference: 'RCPT-9');

    $reversal = blService()->reversePayment($payment, 'Entered on the wrong folio');

    expect($reversal->amount)->toBe(-100000)
        ->and($reversal->type)->toBe(PaymentType::Reversal)
        ->and($reversal->original_payment_id)->toBe($payment->id)
        ->and($folio->totals()['payments'])->toBe(0);

    expect(fn () => blService()->reversePayment($payment, 'Again'))
        ->toThrow(LedgerException::class, 'already been')
        ->and(fn () => blService()->reversePayment($reversal, 'Undo'))
        ->toThrow(LedgerException::class, 'received payment');

    $online = blService()->recordPayment($folio, 50000, PaymentMethod::Gateway, gatewayReference: 'ref_online');

    expect(fn () => blService()->reversePayment($online, 'Oops'))
        ->toThrow(LedgerException::class, 'gateway');
});

it('records a gateway payment once, however often it is confirmed', function () {
    $folio = blFolio();

    $first = blService()->recordPayment($folio, 75000, PaymentMethod::Gateway, gatewayReference: 'ref_abc');
    $again = blService()->recordPayment($folio, 75000, PaymentMethod::Gateway, gatewayReference: 'ref_abc');

    expect($again->id)->toBe($first->id)
        ->and(Payment::count())->toBe(1)
        ->and($folio->totals()['payments'])->toBe(75000);

    expect(fn () => blService()->recordPayment($folio, 80000, PaymentMethod::Gateway, gatewayReference: 'ref_abc'))
        ->toThrow(LedgerException::class, 'different payment')
        ->and(fn () => blService()->recordPayment($folio, 75000, PaymentMethod::Gateway))
        ->toThrow(LedgerException::class, 'gateway reference');
});

it('closes a settled folio, refuses charges while it is closed, and reopens it with a reason', function () {
    $folio = blFolio();
    blService()->postCharge($folio, Outlet::Service, 'Laundry', 100000);

    expect(fn () => blService()->close($folio))->toThrow(LedgerException::class, 'balance');

    blService()->recordPayment($folio, 100000, PaymentMethod::Cash);
    $closed = blService()->close($folio);

    expect($closed->status)->toBe(Folio::CLOSED)
        ->and($closed->closed_at)->not->toBeNull();

    expect(fn () => blService()->postCharge($folio, Outlet::Bar, 'Late drink', 5000))
        ->toThrow(LedgerException::class, 'closed')
        ->and(fn () => blService()->reopen($folio, ' '))
        ->toThrow(LedgerException::class, 'reason');

    expect(blService()->reopen($folio, 'Late bar charge')->status)->toBe(Folio::OPEN);

    blService()->postCharge($folio, Outlet::Bar, 'Late drink', 5000);
    blService()->close($folio, allowBalance: true);

    expect($folio->refresh()->status)->toBe(Folio::CLOSED)
        ->and($folio->balance())->toBe(5000)
        ->and(ActivityLog::where('action', 'folio.closed')->latest('id')->first()->after['closed_with_balance'])->toBeTrue();
});

it('never edits or deletes financial records', function () {
    $folio = blFolio();
    $item = blService()->postCharge($folio, Outlet::Bar, 'Drinks', 100000);
    $payment = blService()->recordPayment($folio, 50000, PaymentMethod::Cash);

    expect(fn () => $item->update(['amount' => 1]))->toThrow(LedgerException::class, 'cannot be edited')
        ->and(fn () => $payment->update(['amount' => 1]))->toThrow(LedgerException::class, 'cannot be edited')
        ->and(fn () => $item->delete())->toThrow(LedgerException::class, 'cannot be deleted')
        ->and(fn () => $payment->delete())->toThrow(LedgerException::class, 'cannot be deleted')
        ->and(fn () => $folio->delete())->toThrow(LedgerException::class, 'cannot be deleted');

    expect(FolioItem::first()->amount)->toBe(100000)
        ->and(Payment::first()->amount)->toBe(50000);
});

it('posts the stay to the folio as one line per night plus tax, once', function () {
    $booking = blBook();

    $items = blService()->postRoomCharges($booking);
    $folio = Folio::where('booking_id', $booking->id)->first();

    expect($items->count())->toBe(3)
        ->and($items->pluck('line_type')->all())->toBe(['night', 'night', 'tax'])
        ->and($items->pluck('amount')->all())->toBe([2500000, 2500000, 375000])
        ->and($items->take(2)->map(fn (FolioItem $i) => $i->business_date->toDateString())->all())
        ->toBe([now()->addDays(10)->toDateString(), now()->addDays(11)->toDateString()])
        ->and($folio->balance())->toBe($booking->total)
        ->and($booking->total)->toBe(5375000);

    expect(fn () => blService()->postRoomCharges($booking))
        ->toThrow(LedgerException::class, 'already been posted');
});

it('posts extra-guest fees into the nights and the promo discount as a credit', function () {
    $type = RoomType::create([
        'name' => 'Family', 'base_price' => 2500000, 'extra_person_fee' => 500000, 'base_occupancy' => 2,
        'max_adults' => 3, 'max_children' => 2, 'bed_type' => 'King', 'is_active' => true,
    ]);
    $room = Room::create(['room_number' => 'F1', 'floor' => 1, 'room_type_id' => $type->id]);
    PromoCode::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 1000, 'is_active' => true]);

    $booking = blBook(['roomType' => $type, 'room' => $room, 'adults' => 3, 'promoCode' => 'WELCOME10']);
    $items = blService()->postRoomCharges($booking);

    expect($items->pluck('line_type')->all())->toBe(['night', 'night', 'discount', 'tax'])
        ->and($items->pluck('amount')->all())->toBe([3000000, 3000000, -500000, 412500])
        ->and(Folio::where('booking_id', $booking->id)->first()->balance())->toBe(5912500)
        ->and($booking->total)->toBe(5912500);
});

it('posts room charges that add up to the booking total for every tax and service charge setting', function (string $taxIncluded, string $serviceRate, string $serviceIncluded) {
    HotelSettings::set('tax_included', $taxIncluded);
    HotelSettings::set('service_charge_rate', $serviceRate);
    HotelSettings::set('service_charge_included', $serviceIncluded);

    $booking = blBook();
    $items = blService()->postRoomCharges($booking);
    $folio = Folio::where('booking_id', $booking->id)->first();

    expect((int) $items->sum('amount'))->toBe($booking->total)
        ->and($folio->balance())->toBe($booking->total);
})->with([
    'tax added' => ['0', '0', '0'],
    'tax included' => ['1', '0', '0'],
    'service charge and tax added' => ['0', '10', '0'],
    'service charge included, tax added' => ['0', '10', '1'],
    'service charge added, tax included' => ['1', '10', '0'],
    'service charge and tax included' => ['1', '10', '1'],
]);