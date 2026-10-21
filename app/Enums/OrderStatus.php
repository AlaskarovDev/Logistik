<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum OrderStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Planned = 'planned';
    case Picking = 'picking';
    case Picked = 'picked';
    case Loaded = 'loaded';
    case InTransit = 'in_transit';
    case Delivered = 'delivered';
    case PartiallyDelivered = 'partially_delivered';
    case Failed = 'failed';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => __('Yeni'),
            self::Planned => __('Planlaşdırılıb'),
            self::Picking => __('Yığılır'),
            self::Picked => __('Yığılıb'),
            self::Loaded => __('Yüklənib'),
            self::InTransit => __('Yoldadır'),
            self::Delivered => __('Çatdırılıb'),
            self::PartiallyDelivered => __('Qismən çatdırılıb'),
            self::Failed => __('Çatdırılmayıb'),
            self::Returned => __('Anbara qaytarılıb'),
            self::Cancelled => __('Ləğv edilib'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::Planned, self::Picking, self::Picked => 'info',
            self::Loaded, self::InTransit => 'warning',
            self::Delivered => 'success',
            self::PartiallyDelivered => 'warning',
            self::Failed, self::Cancelled => 'danger',
            self::Returned => 'gray',
        };
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::New => [self::Planned, self::Picking, self::Cancelled],
            self::Planned => [self::New, self::Picking, self::Picked, self::Loaded, self::InTransit, self::Cancelled],
            self::Picking => [self::Picked, self::Planned, self::New],
            self::Picked => [self::Loaded, self::Planned, self::New],
            self::Loaded => [self::InTransit, self::Planned, self::New],
            self::InTransit => [self::Delivered, self::PartiallyDelivered, self::Failed],
            self::Failed => [self::New, self::Returned, self::Cancelled],
            self::PartiallyDelivered => [self::Returned],
            self::Delivered, self::Returned, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Statuses in which an order may still be added to a trip. */
    public static function plannable(): array
    {
        return [self::New, self::Failed];
    }

    public function isFinal(): bool
    {
        return $this->allowedTransitions() === [] || $this === self::PartiallyDelivered;
    }

    /** Statuses in which the ERP may still overwrite order content. */
    public function isEditable(): bool
    {
        return in_array($this, [self::New, self::Failed], true);
    }
}
