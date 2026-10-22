<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Sales / distribution region (legacy "kyp_regions"): groups orders, vehicles and trips. */
class Region extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'sort' => 0, 'color' => '#2563eb'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('is_default');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort')->orderBy('name');
    }

    public function label(): string
    {
        return "{$this->name} ({$this->code})";
    }

    /** The user's default region, else their first one, else the first active region. */
    public static function defaultFor(?User $user): ?self
    {
        $own = $user ? static::query()->active()->whereHas('users', fn ($q) => $q->whereKey($user->id))
            ->get()->sortByDesc(fn (self $r) => (int) ($r->users->firstWhere('id', $user->id)?->pivot?->is_default)) : collect();

        return $own->first() ?? static::query()->active()->first();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['code', 'name', 'warehouse_id', 'is_active'])->logOnlyDirty();
    }
}
