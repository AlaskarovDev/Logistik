<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum VehicleType: string implements HasLabel
{
    case Car = 'car';
    case Van = 'van';
    case Truck = 'truck';
    case Refrigerated = 'refrigerated';
    case Motorcycle = 'motorcycle';

    public function getLabel(): string
    {
        return match ($this) {
            self::Car => __('Minik'),
            self::Van => __('Furqon'),
            self::Truck => __('Yük maşını'),
            self::Refrigerated => __('Soyuducu'),
            self::Motorcycle => __('Motosiklet'),
        };
    }
}
