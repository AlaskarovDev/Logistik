<?php

namespace App\Models\Wms;

use App\Models\Concerns\HasExternalReference;
use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Inbound document (ASN / purchase receipt). */
class Receipt extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity;

    public const STATUSES = [
        'expected' => 'Gözlənilir', 'receiving' => 'Qəbul edilir', 'received' => 'Qəbul edilib',
        'closed' => 'Bağlanıb', 'cancelled' => 'Ləğv edilib',
    ];

    protected $guarded = ['id', 'status'];

    protected $attributes = ['status' => 'expected', 'source' => 'manual', 'blind' => false];

    protected function casts(): array
    {
        return ['expected_at' => 'date', 'received_at' => 'datetime', 'blind' => 'boolean'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class)->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(WarehouseTask::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['expected', 'receiving'], true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'supplier_name', 'expected_at'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
