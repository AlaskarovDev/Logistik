<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum TripStatus: string implements HasColor, HasLabel
{
    /** Being built by the dispatcher; orders are reserved but editable. */
    case Draft = 'draft';
    /** Plan is fixed: picking / loading may start, the driver sees the trip. */
    case Ready = 'ready';
    /** Driver has left the depot. */
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Qaralama'),
            self::Ready => __('Hazır'),
            self::InProgress => __('Yoldadır'),
            self::Completed => __('Tamamlanıb'),
            self::Cancelled => __('Ləğv edilib'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Ready => 'info',
            self::InProgress => 'warning',
            self::Completed => 'success',
            self::Cancelled => 'danger',
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Ready;
    }
}
