<?php

namespace App\Http\Controllers;

use App\Jobs\FetchCityUnits;
use App\Support\Geo\OsmUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/** Administrative units of a city for the zone wizard (OSM, cached). */
class GeoController extends Controller
{
    public function cityUnits(int $osmId, OsmUnits $units): JsonResponse
    {
        abort_unless(Gate::allows('zones.view'), 403);
        abort_if($units->city($osmId) === null, 404);

        if ($hit = $units->cached($osmId)) {
            return response()->json($hit);
        }

        if ($error = Cache::pull("geo:city-error:{$osmId}")) {
            $stale = $units->cached($osmId, allowStale: true);

            return $stale
                ? response()->json($stale + ['stale' => true])
                : response()->json(['error' => __('İnzibati sərhədlər yüklənmədi (OSM xidməti cavab vermir). Zonanı əl ilə çəkə bilərsiniz.'), 'detail' => $error], 503);
        }

        // First request for this city: fetch in the background, the page polls.
        FetchCityUnits::dispatch($osmId);

        return response()->json(['pending' => true], 202);
    }
}
