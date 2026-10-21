<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WarehouseType: string implements HasLabel
{
    case Distribution = 'distribution';
    case Store = 'store';
    case Returns = 'returns';
    case ThirdParty = 'third_party';
    case Transit = 'transit';

    public function getLabel(): string
    {
        return match ($this) {
            self::Distribution => __('Paylama mərkəzi'),
            self::Store => __('Mağaza'),
            self::Returns => __('Qaytarma anbarı'),
            self::ThirdParty => __('3PL / kənar'),
            self::Transit => __('Tranzit'),
        };
    }
}
