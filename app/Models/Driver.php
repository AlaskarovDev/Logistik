<?php

namespace App\Models;

use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Driver extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    protected $guarded = ['id', 'last_lat', 'last_lng', 'last_seen_at', 'last_battery', 'last_is_mock'];

    protected $attributes = [
        'is_active' => true, 'source' => 'manual', 'shift_start' => '08:00', 'shift_end' => '19:00',
        'can_collect_cash' => true, 'allow_remote_delivery' => false, 'enforce_sequence' => false,
        'require_inspection' => true, 'track_location' => true,
    ];

    protected function casts(): array
    {
        return [
            'license_expires_at' => 'date',
            'can_collect_cash' => 'boolean',
            'allow_remote_delivery' => 'boolean',
            'enforce_sequence' => 'boolean',
            'require_inspection' => 'boolean',
            'track_location' => 'boolean',
            'is_active' => 'boolean',
            'pay_per_trip' => 'float',
            'pay_per_stop' => 'float',
            'pay_per_km' => 'float',
            'last_is_mock' => 'boolean',
            'last_lat' => 'float',
            'last_lng' => 'float',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function defaultVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'default_vehicle_id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function absences(): HasMany
    {
        return $this->hasMany(DriverAbsence::class)->orderBy('date_from');
    }

    /** Drivers who are not on leave that day. */
    public function scopeAvailableOn(Builder $query, CarbonInterface $date): Builder
    {
        return $query->whereDoesntHave('absences', fn (Builder $query) => $query
            ->whereDate('date_from', '<=', $date->toDateString())->whereDate('date_to', '>=', $date->toDateString()));
    }

    public function absenceOn(CarbonInterface $date): ?DriverAbsence
    {
        $day = $date->toDateString();

        return $this->loadMissing('absences')->absences
            ->first(fn (DriverAbsence $a) => $a->date_from->toDateString() <= $day && $a->date_to->toDateString() >= $day);
    }

    /**
     * Active drivers for a select on a given day; those on leave are listed apart.
     *
     * @return array<string, array<int, string>>
     */
    public static function optionsFor(CarbonInterface $date): array
    {
        [$away, $free] = static::query()->with('absences')->where('is_active', true)->orderBy('name')->get()
            ->partition(fn (Driver $d) => $d->absenceOn($date) !== null);

        return array_filter([
            __('İşdədir') => $free->pluck('name', 'id')->all(),
            __('Həmin gün işdə deyil') => $away->mapWithKeys(fn (Driver $d) => [$d->id => $d->name.' ('.$d->absenceOn($date)->describe().')'])->all(),
        ]);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(10));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logExcept(['last_lat', 'last_lng', 'last_seen_at', 'last_battery', 'last_is_mock', 'updated_at'])
            ->logAll()->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
