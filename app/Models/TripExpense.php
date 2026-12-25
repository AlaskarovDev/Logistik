<?php

namespace App\Models;

use App\Services\Costs\TripExpenseFeed;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class TripExpense extends Model
{
    use BelongsToTenant, LogsActivity;

    public const TYPES = [
        'toll' => 'Yol haqqı', 'parking' => 'Parklanma', 'loading' => 'Yükləmə / boşaltma', 'per_diem' => 'Ezamiyyə / yemək',
        'fine' => 'Cərimə', 'repair' => 'Yolda təmir', 'hire' => 'İcarə / subpodrat', 'other' => 'Digər',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    protected static function booted(): void
    {
        static::created(fn (TripExpense $e) => app(TripExpenseFeed::class)->expenseSaved($e));
        static::updated(fn (TripExpense $e) => $e->wasChanged(['trip_id', 'type', 'amount', 'note']) ? app(TripExpenseFeed::class)->expenseSaved($e) : null);
        static::deleted(fn (TripExpense $e) => app(TripExpenseFeed::class)->expenseDeleted($e));
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['trip_id', 'type', 'amount', 'note'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
