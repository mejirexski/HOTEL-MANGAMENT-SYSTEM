<?php

namespace App\Support\Billing;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class BillingAccess
{
    public const VIEW = ['owner', 'general-manager', 'receptionist', 'cashier'];
    public const POST = ['owner', 'general-manager', 'receptionist', 'cashier'];   // payments, charges, room charges
    public const ADJUST = ['owner', 'general-manager'];                            // credits, reversals, close, reopen

    public static function canView(?User $user = null): bool
    {
        return self::has($user, self::VIEW);
    }

    public static function canPost(?User $user = null): bool
    {
        return self::has($user, self::POST);
    }

    public static function canAdjust(?User $user = null): bool
    {
        return self::has($user, self::ADJUST);
    }

    private static function has(?User $user, array $roles): bool
    {
        $user ??= Auth::user();

        return $user !== null && $user->hasAnyRole($roles);
    }
}