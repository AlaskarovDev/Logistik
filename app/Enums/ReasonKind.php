<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ReasonKind: string implements HasLabel
{
    case DeliveryFailed = 'delivery_failed';
    case PartialDelivery = 'partial_delivery';
    case Return = 'return';
    case StockAdjustment = 'stock_adjustment';
    case Damage = 'damage';

    public function getLabel(): string
    {
        return match ($this) {
            self::DeliveryFailed => __('Çatdırılmama'),
            self::PartialDelivery => __('Qismən çatdırılma'),
            self::Return => __('Qaytarma'),
            self::StockAdjustment => __('Stok düzəlişi'),
            self::Damage => __('Zədə / brak'),
        };
    }
}
