<?php

namespace App\Http\Controllers;

use App\Models\Wms\Package;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** 100 × 150 mm labels: ?order=ID, ?list=ID (whole pick list) or ?wave=ID. */
class PackageLabelController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless(Gate::allows('picking.view'), 403);
        $data = $request->validate(['order' => ['nullable', 'integer'], 'list' => ['nullable', 'integer'], 'wave' => ['nullable', 'integer']]);
        abort_if(array_filter($data) === [], 422);

        $packages = Package::query()->with(['order.customer', 'order.tripStop', 'order.trip.vehicle'])
            ->when($data['order'] ?? null, fn ($q, $id) => $q->where('order_id', $id))
            ->when($data['list'] ?? null, fn ($q, $id) => $q->whereHas('order.trip', fn ($q) => $q
                ->whereIn('id', \App\Models\Wms\PickList::query()->whereKey($id)->select('trip_id'))))
            ->when($data['wave'] ?? null, fn ($q, $id) => $q->whereHas('order.trip', fn ($q) => $q
                ->whereIn('id', \App\Models\Wms\PickList::query()->where('wave_id', $id)->select('trip_id'))))
            ->limit(2000)->get()
            ->sortBy(fn (Package $p) => [$p->order->trip_id, $p->order->tripStop?->sequence ?? 0, $p->order_id, $p->no])->values();
        abort_if($packages->isEmpty(), 404);

        return view('print.labels', [
            'packages' => $packages,
            'totals' => Package::query()->whereIn('order_id', $packages->pluck('order_id')->unique())->selectRaw('order_id, count(*) as n')->groupBy('order_id')->pluck('n', 'order_id'),
        ]);
    }
}
