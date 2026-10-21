<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    case Credit = 'credit';
    case Cash = 'cash';
    case Card = 'card';
    case Transfer = 'transfer';
    case Prepaid = 'prepaid';

    public function getLabel(): string
    {
        return match ($this) {
            self::Credit => __('Nisyə (kredit)'),
            self::Cash => __('Nağd (COD)'),
            self::Card => __('Kart (COD)'),
            self::Transfer => __('Köçürmə'),
            self::Prepaid => __('Əvvəlcədən ödənilib'),
        };
    }

    /** Payment the driver must collect on delivery. */
    public function isCollectedOnDelivery(): bool
    {
        return in_array($this, [self::Cash, self::Card], true);
    }
}
