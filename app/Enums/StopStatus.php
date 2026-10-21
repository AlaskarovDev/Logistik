<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum StopStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Arrived = 'arrived';
    case Completed = 'completed';
    case Partial = 'partial';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => __('Gözləyir'),
            self::Arrived => __('Çatıb'),
            self::Completed => __('Çatdırılıb'),
            self::Partial => __('Qismən'),
            self::Failed => __('Çatdırılmayıb'),
            self::Skipped => __('Keçilib'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Arrived => 'info',
            self::Completed => 'success',
            self::Partial => 'warning',
            self::Failed => 'danger',
            self::Skipped => 'gray',
        };
    }

    public function isDone(): bool
    {
        return in_array($this, [self::Completed, self::Partial, self::Failed], true);
    }
}
