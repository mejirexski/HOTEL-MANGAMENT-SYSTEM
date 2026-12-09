<?php

namespace App\Enums;

enum PaymentType: string
{
    case Payment = 'payment';
    case Deposit = 'deposit';
    case Refund = 'refund';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::Payment => 'Payment',
            self::Deposit => 'Deposit',
            self::Refund => 'Refund',
            self::Reversal => 'Reversal',
        };
    }
}