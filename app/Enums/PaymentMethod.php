<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Transfer = 'transfer';
    case PosTerminal = 'pos_terminal';
    case Gateway = 'gateway';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Transfer => 'Bank transfer',
            self::PosTerminal => 'POS terminal',
            self::Gateway => 'Online (gateway)',
        };
    }
}