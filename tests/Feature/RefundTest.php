<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Enums\RefundStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\Payment;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Billing\FolioService;
use App\Support\Billing\LedgerException;
use App\Support\Billing\RefundService;
use App\Support\Bookings\BookingService;

function rfRefunds(): RefundService
{
    return app(RefundService::class);
}

/** A two-night booking at N25,000 a night, 10 days from now unless told otherwise. */
function rfBooking(array $args = []): Booking
{
    $type = RoomType::firstOrCreate(
        ['name' => 'Deluxe'],
        ['base_price' => 2500000, 'max_adults' => 3, 'max_children' => 2, 'bed_type' => 'King', 'is_active' => true],
    );
    $room = Room::create(['room_number' => 'R' . uniqid(), 'floor' => 1, 'room_type_id' => $type->id]);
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

function rfFolio(?Booking $booking = null): Folio
{
    return app(FolioService::class)->primaryFolio($booking ?? rfBooking());
}

function rfPay(Folio $folio, int $amount, PaymentMethod $method = PaymentMethod::Cash, bool $deposit = false): Payment
{
    return app(FolioService::class)->recordPayment($folio, $amount, $method, null, $deposit);
}

function rfUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('lets staff ask for a refund and a manager approve it as a negative payment linked to the original', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $folio = rfFolio();
    $payment = rfPay($folio, 100000, PaymentMethod::Transfer, true);

    $request = rfRefunds()->request($payment, 40000, 'Guest left early', null, $cashier);

    expect($request->status)->toBe(RefundStatus::Pending)
        ->and($request->method)->toBe(PaymentMethod::Transfer)
        ->and($request->requested_by)->toBe($cashier->id)
        ->and($folio->totals()['payments'])->toBe(100000);   // nothing moves until a manager approves

    $approved = rfRefunds()->approve($request, 'Agreed', $manager);
    $refund = Payment::find($approved->refund_payment_id);

    expect($approved->status)->toBe(RefundStatus::Approved)
        ->and($approved->decided_by)->toBe($manager->id)
        ->and($refund->amount)->toBe(-40000)
        ->and($refund->type)->toBe(PaymentType::Refund)
        ->and($refund->original_payment_id)->toBe($payment->id)
        ->and($refund->method)->toBe(PaymentMethod::Transfer)
        ->and($folio->totals()['payments'])->toBe(60000);
});

it('refuses refund requests that make no sense', function () {
    $cashier = rfUser('cashier');
    $folio = rfFolio();
    $cash = rfPay($folio, 100000);
    $online = app(FolioService::class)->recordPayment($folio, 50000, PaymentMethod::Gateway, null, false, null, null, 'ref_online_1');
    $mistake = rfPay($folio, 20000);
    $reversal = app(FolioService::class)->reversePayment($mistake, 'Entered twice');

    expect(fn () => rfRefunds()->request($cash, 0, 'Reason', null, $cashier))->toThrow(LedgerException::class, 'more than zero')
        ->and(fn () => rfRefunds()->request($cash, 1000, ' ', null, $cashier))->toThrow(LedgerException::class, 'reason')
        ->and(fn () => rfRefunds()->request($cash, 100001, 'Too much', null, $cashier))->toThrow(LedgerException::class, 'At most')
        ->and(fn () => rfRefunds()->request($cash, 1000, 'No rights', null, rfUser('housekeeping')))->toThrow(LedgerException::class, 'permission')
        ->and(fn () => rfRefunds()->request($online, 1000, 'Online', null, $cashier))->toThrow(LedgerException::class, 'gateway')
        ->and(fn () => rfRefunds()->request($reversal, 1000, 'Undo', null, $cashier))->toThrow(LedgerException::class, 'received payment')
        ->and(fn () => rfRefunds()->request($cash, 1000, 'Odd method', PaymentMethod::Gateway, $cashier))->toThrow(LedgerException::class, 'cash, by transfer');
});

it('counts pending requests against what can still be refunded', function () {
    $cashier = rfUser('cashier');
    $payment = rfPay(rfFolio(), 100000);

    rfRefunds()->request($payment, 60000, 'First', null, $cashier);

    expect(rfRefunds()->refundable($payment))->toBe(40000)
        ->and(fn () => rfRefunds()->request($payment, 50000, 'Second', null, $cashier))->toThrow(LedgerException::class, 'At most');

    rfRefunds()->request($payment, 40000, 'Third', null, $cashier);

    expect(rfRefunds()->refundable($payment))->toBe(0)
        ->and(fn () => rfRefunds()->request($payment, 1, 'Fourth', null, $cashier))->toThrow(LedgerException::class, 'Nothing is left');
});

it('lets only a manager approve, and nobody but the owner approve their own request', function () {
    $cashier = rfUser('cashier');
    $receptionist = rfUser('receptionist');
    $manager = rfUser('general-manager');
    $otherManager = rfUser('general-manager');
    $owner = rfUser('owner');
    $payment = rfPay(rfFolio(), 100000);

    $byCashier = rfRefunds()->request($payment, 10000, 'Reason', null, $cashier);

    expect(fn () => rfRefunds()->approve($byCashier, null, $cashier))->toThrow(LedgerException::class, 'manager')
        ->and(fn () => rfRefunds()->approve($byCashier, null, $receptionist))->toThrow(LedgerException::class, 'manager');

    $byManager = rfRefunds()->request($payment, 10000, 'Reason', null, $manager);

    expect(fn () => rfRefunds()->approve($byManager, null, $manager))->toThrow(LedgerException::class, 'someone other')
        ->and(rfRefunds()->approve($byManager, null, $otherManager)->status)->toBe(RefundStatus::Approved);

    $byOwner = rfRefunds()->request($payment, 10000, 'Reason', null, $owner);

    expect(rfRefunds()->approve($byOwner, null, $owner)->status)->toBe(RefundStatus::Approved);
});

it('checks the amount again at approval', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $payment = rfPay(rfFolio(), 100000);

    $request = rfRefunds()->request($payment, 60000, 'Reason', null, $cashier);

    app(FolioService::class)->reversePayment($payment, 'Entered twice');

    expect(fn () => rfRefunds()->approve($request, null, $manager))->toThrow(LedgerException::class, 'can still be refunded');

    expect($request->refresh()->status)->toBe(RefundStatus::Pending)
        ->and(Payment::where('type', PaymentType::Refund->value)->count())->toBe(0);
});

it('lets a manager reject with a note, and the person who asked withdraw, and frees the money again', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $payment = rfPay(rfFolio(), 100000);

    $request = rfRefunds()->request($payment, 10000, 'Reason', null, $cashier);

    expect(fn () => rfRefunds()->reject($request, 'No', $cashier))->toThrow(LedgerException::class, 'manager')
        ->and(fn () => rfRefunds()->reject($request, ' ', $manager))->toThrow(LedgerException::class, 'reason');

    $rejected = rfRefunds()->reject($request, 'Not allowed by policy', $manager);

    expect($rejected->status)->toBe(RefundStatus::Rejected)
        ->and($rejected->decision_note)->toBe('Not allowed by policy')
        ->and(Payment::where('type', PaymentType::Refund->value)->count())->toBe(0)
        ->and(fn () => rfRefunds()->approve($request, null, $manager))->toThrow(LedgerException::class, 'already')
        ->and(rfRefunds()->refundable($payment))->toBe(100000);

    $second = rfRefunds()->request($payment, 10000, 'Reason', null, $cashier);

    expect(fn () => rfRefunds()->withdraw($second, rfUser('receptionist')))->toThrow(LedgerException::class, 'Only the person who asked')
        ->and(rfRefunds()->withdraw($second, $cashier)->status)->toBe(RefundStatus::Cancelled)
        ->and(rfRefunds()->refundable($payment))->toBe(100000);
});

it('allows several part refunds up to the full payment and then no reversal', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $folio = rfFolio();
    $payment = rfPay($folio, 100000);

    rfRefunds()->approve(rfRefunds()->request($payment, 30000, 'Part one', null, $cashier), null, $manager);
    rfRefunds()->approve(rfRefunds()->request($payment, 70000, 'Part two', null, $cashier), null, $manager);

    expect($folio->totals()['payments'])->toBe(0)
        ->and(fn () => rfRefunds()->request($payment, 1, 'More', null, $cashier))->toThrow(LedgerException::class, 'Nothing is left')
        ->and(fn () => app(FolioService::class)->reversePayment($payment, 'Undo'))->toThrow(LedgerException::class, 'already been');
});

it('writes every request, approval, rejection and withdrawal to the audit log', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $payment = rfPay(rfFolio(), 100000);

    rfRefunds()->approve(rfRefunds()->request($payment, 10000, 'One', null, $cashier), null, $manager);
    rfRefunds()->reject(rfRefunds()->request($payment, 10000, 'Two', null, $cashier), 'Not allowed', $manager);
    rfRefunds()->withdraw(rfRefunds()->request($payment, 10000, 'Three', null, $cashier), $cashier);

    expect(ActivityLog::where('action', 'refund.requested')->count())->toBe(3)
        ->and(ActivityLog::where('action', 'refund.approved')->count())->toBe(1)
        ->and(ActivityLog::where('action', 'refund.rejected')->count())->toBe(1)
        ->and(ActivityLog::where('action', 'refund.withdrawn')->count())->toBe(1);
});

it('closes the bill of a cancelled booking once the deposit has been refunded', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $booking = rfBooking();
    $folio = rfFolio($booking);
    $payment = rfPay($folio, 100000, PaymentMethod::Cash, true);

    $booking->update(['status' => BookingStatus::Cancelled]);

    rfRefunds()->approve(rfRefunds()->request($payment, 100000, 'Cancelled in time', null, $cashier), null, $manager);

    expect($folio->refresh()->status)->toBe(Folio::CLOSED)
        ->and($folio->balance())->toBe(0);
});

it('leaves the bill of a booking that is still going open after a refund', function () {
    $cashier = rfUser('cashier');
    $manager = rfUser('general-manager');
    $folio = rfFolio();
    $payment = rfPay($folio, 100000, PaymentMethod::Cash, true);

    rfRefunds()->approve(rfRefunds()->request($payment, 100000, 'Changed plans', null, $cashier), null, $manager);

    expect($folio->refresh()->status)->toBe(Folio::OPEN);
});

it('suggests the refund the cancellation terms allow', function () {
    $nonRefundable = RatePlan::create([
        'name' => 'Non-refundable', 'adjustment_bps' => 0, 'extra_per_night' => 0, 'is_refundable' => false, 'is_active' => true,
    ]);

    $inTime = rfBooking();
    rfPay(rfFolio($inTime), 100000, PaymentMethod::Cash, true);

    $fixedRate = rfBooking(['ratePlan' => $nonRefundable]);
    rfPay(rfFolio($fixedRate), 100000, PaymentMethod::Cash, true);

    $tooLate = rfBooking(['checkIn' => now()->addDay()->toDateString(), 'checkOut' => now()->addDays(3)->toDateString()]);
    rfPay(rfFolio($tooLate), 100000, PaymentMethod::Cash, true);

    $unpaid = rfBooking();

    expect(rfRefunds()->suggestedRefundOnCancellation($inTime)['amount'])->toBe(100000)
        ->and(rfRefunds()->suggestedRefundOnCancellation($fixedRate)['amount'])->toBe(0)
        ->and(rfRefunds()->suggestedRefundOnCancellation($fixedRate)['reason'])->toContain('non-refundable')
        ->and(rfRefunds()->suggestedRefundOnCancellation($tooLate)['amount'])->toBe(0)
        ->and(rfRefunds()->suggestedRefundOnCancellation($tooLate)['reason'])->toContain('ended')
        ->and(rfRefunds()->suggestedRefundOnCancellation($unpaid)['amount'])->toBe(0);
});