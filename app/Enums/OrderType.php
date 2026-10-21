<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum OrderType: string implements HasLabel
{
    case Delivery = 'delivery';
    case Pickup = 'pickup';
    case Return = 'return';

    public function getLabel(): string
    {
        return match ($this) {
            self::Delivery => __('Çatdırılma'),
            self::Pickup => __('Götürmə'),
            self::Return => __('Qaytarma'),
        };
    }
}
