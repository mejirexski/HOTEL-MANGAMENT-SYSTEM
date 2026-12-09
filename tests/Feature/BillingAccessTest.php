<?php

use App\Models\User;
use App\Support\Billing\BillingAccess;

it('limits billing actions by role', function (string $role, bool $view, bool $post, bool $adjust) {
    $user = User::factory()->create();
    $user->assignRole($role);

    expect(BillingAccess::canView($user))->toBe($view)
        ->and(BillingAccess::canPost($user))->toBe($post)
        ->and(BillingAccess::canAdjust($user))->toBe($adjust);
})->with([
    'owner' => ['owner', true, true, true],
    'general manager' => ['general-manager', true, true, true],
    'receptionist' => ['receptionist', true, true, false],
    'cashier' => ['cashier', true, true, false],
    'bar manager' => ['bar-manager', false, false, false],
    'housekeeping' => ['housekeeping', false, false, false],
    'guest' => ['guest', false, false, false],
]);