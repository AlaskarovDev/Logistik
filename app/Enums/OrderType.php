<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum OrderType: string implements HasLabel
{
    case Delivery = 'delivery';
    case Pickup = 'pickup';
    case Return = 'return';

    /** Goods are collected at the customer and brought back, not carried out from the depot. */
    public function isCollected(): bool
    {
        return $this !== self::Delivery;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Delivery => __('Çatdırılma'),
            self::Pickup => __('Götürmə'),
            self::Return => __('Qaytarma'),
        };
    }
}
