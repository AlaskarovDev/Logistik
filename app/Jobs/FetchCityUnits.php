<?php

namespace App\Jobs;

use App\Support\Geo\OsmUnits;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Fetch a city's administrative units from Overpass (can take ~2 minutes for Baku). */
class FetchCityUnits implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 400;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public int $osmId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->osmId;
    }

    public function handle(OsmUnits $units): void
    {
        try {
            $units->fetch($this->osmId);
            Cache::forget("geo:city-error:{$this->osmId}");
        } catch (\Throwable $e) {
            Cache::put("geo:city-error:{$this->osmId}", $e->getMessage(), 300);
            Log::warning('Overpass fetch failed', ['osm_id' => $this->osmId, 'error' => $e->getMessage()]);
        }
    }
}
