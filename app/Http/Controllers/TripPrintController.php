<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

class TripPrintController extends Controller
{
    public function __invoke(Trip $trip): View
    {
        abort_unless(Gate::allows('trips.view'), 403);

        $trip->load(['warehouse', 'driver', 'vehicle', 'stops.customer', 'stops.orders.lines']);

        // Loading list: last stop is loaded first (LIFO), so group by stop in reverse.
        $loading = $trip->stops->sortByDesc('sequence')->flatMap(fn ($stop) => $stop->orders->flatMap(fn ($order) => $order->lines->map(fn ($line) => [
            'seq' => $stop->sequence,
            'sku' => $line->sku,
            'name' => $line->name,
            'unit' => $line->unit,
            'qty' => $line->quantity,
            'kg' => $line->weight_kg,
        ])));

        $totals = $loading->groupBy(fn ($l) => $l['sku'].'|'.$l['unit'])->map(fn ($rows) => [
            'sku' => $rows->first()['sku'],
            'name' => $rows->first()['name'],
            'unit' => $rows->first()['unit'],
            'qty' => $rows->sum('qty'),
            'kg' => $rows->sum('kg'),
        ])->sortBy('name')->values();

        activity('print')->performedOn($trip)->event('trip_printed')->log('trip_printed');

        return view('print.trip', compact('trip', 'loading', 'totals'));
    }
}
