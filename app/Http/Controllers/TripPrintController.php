<?php

namespace App\Http\Controllers;

use App\Enums\TripStatus;
use App\Models\Trip;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Printable trip documents: route sheet ("Rut") and loading sheet
 * ("Anbar yükləmə"), for one trip or a batch. Every print is counted.
 */
class TripPrintController extends Controller
{
    public const KINDS = ['all', 'route', 'loading'];

    public function __invoke(Request $request, Trip $trip): View
    {
        abort_unless(Gate::allows('trips.view'), 403);

        return $this->render(new Collection([$trip]), $this->kind($request));
    }

    /** Several trips at once (?ids=1,2,3); draft trips are skipped. */
    public function batch(Request $request): View
    {
        abort_unless(Gate::allows('trips.view'), 403);
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids'))));
        abort_if($ids === [] || count($ids) > 200, 422);

        $trips = Trip::query()->whereIn('id', $ids)->whereNot('status', TripStatus::Draft->value)->whereNot('status', TripStatus::Cancelled->value)
            ->orderBy('planned_date')->orderBy('number')->get();
        abort_if($trips->isEmpty(), 404);

        return $this->render($trips, $this->kind($request));
    }

    private function kind(Request $request): string
    {
        $kind = (string) $request->query('kind', 'all');

        return in_array($kind, self::KINDS, true) ? $kind : 'all';
    }

    private function render(Collection $trips, string $kind): View
    {
        $trips->load(['warehouse', 'region', 'driver', 'vehicle', 'stops.customer', 'stops.orders.lines']);

        $sheets = $trips->map(function (Trip $trip) {
            // Loading list: last stop is loaded first (LIFO), so group by stop in reverse.
            $loading = $trip->stops->sortByDesc('sequence')->flatMap(fn ($stop) => $stop->orders
                ->filter(fn ($order) => $order->type->value !== 'return')
                ->flatMap(fn ($order) => $order->lines->map(fn ($line) => [
                    'seq' => $stop->sequence,
                    'sku' => $line->sku,
                    'name' => $line->name,
                    'unit' => $line->unit,
                    'qty' => $line->quantity,
                    'boxes' => $line->boxes,
                    'kg' => $line->weight_kg,
                ])));

            $totals = $loading->groupBy(fn ($l) => $l['sku'].'|'.$l['unit'])->map(fn ($rows) => [
                'sku' => $rows->first()['sku'],
                'name' => $rows->first()['name'],
                'unit' => $rows->first()['unit'],
                'qty' => $rows->sum('qty'),
                'boxes' => $rows->sum('boxes'),
                'kg' => $rows->sum('kg'),
            ])->sortBy('name')->values();

            return compact('trip', 'loading', 'totals');
        });

        foreach ($trips as $trip) {
            $trip->forceFill(['print_count' => $trip->print_count + 1, 'last_printed_at' => now()])->saveQuietly();
            activity('print')->performedOn($trip)->event('trip_printed')->withProperties(['kind' => $kind])->log('trip_printed');
        }

        return view('print.trip', ['sheets' => $sheets, 'kind' => $kind]);
    }
}
