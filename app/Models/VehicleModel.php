<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A vehicle model (brand + model): which built-in side image it looks like ("kind",
 * see LoadPlan::ART) and, optionally, its own side photo uploaded by the company.
 * "marking" says where the cargo space and the axles are on that photo, in % of
 * the image: {box: {x, y, w, h}, axles: [x, ...], ratio: width / height}.
 * The load plan draws the pallets on the marked photo, else on the built-in image.
 */
class VehicleModel extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['marking' => 'array'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['brand', 'model', 'photo_path', 'marking'])->logOnlyDirty();
    }

    public static function key(?string $brand, ?string $model): string
    {
        return mb_strtolower(trim((string) $brand)).'|'.mb_strtolower(trim((string) $model));
    }

    /** Models of the current company, keyed by key(). */
    public static function keyed(): \Illuminate\Support\Collection
    {
        return static::query()->orderBy('id')->get()
            ->keyBy(fn (self $m) => self::key($m->brand, $m->model));
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? route('fleet.vehicle-model-photo', ['vehicleModel' => $this, 'v' => $this->updated_at?->timestamp]) : null;
    }

    /** True once the cargo space has been drawn on the photo. */
    public function isMarked(): bool
    {
        $box = $this->marking['box'] ?? null;

        return $this->photo_path !== null && is_array($box) && ($box['w'] ?? 0) > 2 && ($box['h'] ?? 0) > 2;
    }

    /**
     * Load plan drawing geometry from the marking, in the shape of LoadPlan::ART:
     * box = [left, top, width, height] in %, axles = key => x in %.
     *
     * @param  list<string>  $keys  axle keys of the plan, front to back (front, drive, trailer / front, rear)
     * @param  array<string, float>  $fallback  positions to use when the axles were not marked
     * @return array{box: array{0: float, 1: float, 2: float, 3: float}, axles: array<string, float>, ratio: float}|null
     */
    public function art(array $keys, array $fallback): ?array
    {
        if (! $this->isMarked()) {
            return null;
        }
        $b = $this->marking['box'];
        $xs = collect($this->marking['axles'] ?? [])->map(fn ($x) => (float) $x)->filter(fn ($x) => $x >= 0 && $x <= 100)->sort()->values();

        $axles = $fallback;
        if ($xs->count() >= count($keys)) {
            // The first marked axles map one to one; the remaining ones form the last group (tandem/tridem).
            $axles = [];
            foreach ($keys as $i => $key) {
                $axles[$key] = $i < count($keys) - 1 ? $xs[$i] : round($xs->slice($i)->avg(), 2);
            }
        } elseif ($xs->count() >= 2) {
            $axles = [$keys[0] => $xs->first(), $keys[count($keys) - 1] => $xs->last()] + $fallback;
        }

        return [
            'box' => [(float) $b['x'], (float) $b['y'], (float) $b['w'], (float) $b['h']],
            'axles' => $axles,
            'ratio' => max(1.0, min(6.0, (float) ($this->marking['ratio'] ?? 3.3))),
        ];
    }
}
