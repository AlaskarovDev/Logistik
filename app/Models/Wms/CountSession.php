<?php

namespace App\Models\Wms;

use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CountSession extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['open' => 'Açıq', 'counting' => 'Sayılır', 'completed' => 'Tamamlanıb', 'cancelled' => 'Ləğv edilib'];

    protected $guarded = ['id', 'status'];

    protected $attributes = ['status' => 'open', 'blind' => true];

    protected function casts(): array
    {
        return ['blind' => 'boolean', 'completed_at' => 'datetime'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CountLine::class)->orderBy('id');
    }
}
