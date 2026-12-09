<?php

namespace App\Enums;

enum Outlet: string
{
    case Rooms = 'rooms';
    case Bar = 'bar';
    case Restaurant = 'restaurant';
    case Gym = 'gym';
    case Service = 'service';

    public function label(): string
    {
        return match ($this) {
            self::Rooms => 'Rooms',
            self::Bar => 'Bar',
            self::Restaurant => 'Restaurant',
            self::Gym => 'Gym',
            self::Service => 'Services',
        };
    }
}