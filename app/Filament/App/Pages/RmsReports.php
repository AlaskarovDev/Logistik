<?php

namespace App\Filament\App\Pages;

use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\ProofOfDelivery;
use App\Models\Trip;
use App\Models\TripStop;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use UnitEnum;

class RmsReports extends Page
{
    protected string $view = 'filament.app.pages.rms-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 70;

    public string $from = '';

    public string $until = '';

    public static function getNavigationLabel(): string
    {
        return __('Hesabatlar');
    }

    public function getTitle(): string
    {
        return __('RMS hesabatları');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('rms_reports.view');
    }

    public function mount(): void
    {
        $this->from = today()->subDays(6)->toDateString();
        $this->until = today()->toDateString();
    }

    /** Trips in the period with everything the reports need (one query set). */
    private function trips(): Collection
    {
        $from = Carbon::parse($this->from ?: today()->subDays(6))->toDateString();
        $until = Carbon::parse($this->until ?: today())->toDateString();

        return Trip::query()->with(['driver', 'stops.customer', 'stops.orders.failedReason'])
            ->whereDate('planned_date', '>=', $from)->whereDate('planned_date', '<=', $until)
            ->whereNot('status', TripStatus::Cancelled->value)
            ->orderBy('planned_date')->orderBy('number')
            ->get();
    }

    public function driverPerformance(): Collection
    {
        $trips = $this->trips();
        $outside = ProofOfDelivery::query()->where('outside_geofence', true)
            ->whereIn('trip_stop_id', $trips->flatMap->stops->pluck('id'))
            ->get(['trip_stop_id'])->pluck('trip_stop_id')->flip();

        return $trips->groupBy('driver_id')->map(function (Collection $driverTrips) use ($outside) {
            $stops = $driverTrips->flatMap->stops;
            $done = $stops->filter(fn (TripStop $s) => $s->status->isDone());
            $total = max(1, $stops->count());
            $timed = $done->filter(fn (TripStop $s) => $s->completed_at !== null);
            $durations = $timed->filter(fn (TripStop $s) => $s->arrived_at !== null)
                ->map(fn (TripStop $s) => $s->arrived_at->diffInMinutes($s->completed_at));

            return [
                'driver' => $driverTrips->first()->driver?->name ?? __('Təyin olunmayıb'),
                'trips' => $driverTrips->count(),
                'stops' => $stops->count(),
                'delivered_pct' => round($stops->where('status', StopStatus::Completed)->count() / $total * 100, 1),
                'partial_pct' => round($stops->where('status', StopStatus::Partial)->count() / $total * 100, 1),
                'failed_pct' => round($stops->where('status', StopStatus::Failed)->count() / $total * 100, 1),
                'on_time_pct' => $timed->isEmpty() ? null : round($timed->filter(fn (TripStop $s) => $this->onTime($s))->count() / $timed->count() * 100, 1),
                'avg_minutes' => $durations->isEmpty() ? null : round($durations->avg(), 1),
                'outside_geofence' => $stops->filter(fn (TripStop $s) => $outside->has($s->id))->count(),
                'km' => round($driverTrips->sum('planned_distance_m') / 1000, 1),
            ];
        })->sortByDesc('stops')->values();
    }

    public function customerIssues(): Collection
    {
        return $this->trips()->flatMap->stops
            ->filter(fn (TripStop $s) => in_array($s->status, [StopStatus::Failed, StopStatus::Partial], true))
            ->groupBy('customer_id')
            ->map(function (Collection $stops) {
                $reason = $stops->flatMap->orders->map(fn ($o) => $o->failedReason?->name)->filter()->countBy()->sortDesc()->keys()->first();

                return [
                    'customer' => $stops->first()->customer?->name,
                    'code' => $stops->first()->customer?->code,
                    'failed' => $stops->where('status', StopStatus::Failed)->count(),
                    'partial' => $stops->where('status', StopStatus::Partial)->count(),
                    'reason' => $reason,
                ];
            })
            ->sortByDesc(fn ($r) => $r['failed'] * 10 + $r['partial'])
            ->take(20)->values();
    }

    public function planVsActual(): Collection
    {
        return $this->trips()->map(fn (Trip $t) => [
            'number' => $t->number,
            'date' => $t->planned_date->format('d.m.Y'),
            'driver' => $t->driver?->name,
            'status' => $t->status->getLabel(),
            'planned_stops' => $t->stops_count,
            'done_stops' => $t->stops->filter(fn (TripStop $s) => $s->status->isDone())->count(),
            'planned_end' => $t->planned_end_at?->format('H:i'),
            'completed' => $t->completed_at?->format('H:i'),
            'delay_min' => $t->planned_end_at && $t->completed_at ? (int) round($t->planned_end_at->diffInMinutes($t->completed_at, false)) : null,
        ]);
    }

    public function exportDrivers(): BinaryFileResponse
    {
        abort_unless(static::canAccess(), 403);

        $path = tempnam(sys_get_temp_dir(), 'rms').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues([__('Sürücü'), __('Reys'), __('Dayanacaq'), __('Çatdırılıb %'), __('Qismən %'), __('Çatdırılmayıb %'),
            __('Vaxtında %'), __('Orta dəq / dayanacaq'), __('Zonadan kənar'), __('Plan km')]));
        foreach ($this->driverPerformance() as $r) {
            $writer->addRow(Row::fromValues([\App\Support\Spreadsheet::safe($r['driver']), $r['trips'], $r['stops'], $r['delivered_pct'], $r['partial_pct'], $r['failed_pct'],
                $r['on_time_pct'], $r['avg_minutes'], $r['outside_geofence'], $r['km']]));
        }
        $writer->close();

        return response()->download($path, "rms-drivers-{$this->from}-{$this->until}.xlsx")->deleteFileAfterSend();
    }

    private function onTime(TripStop $stop): bool
    {
        if ($stop->window_to) {
            return $stop->completed_at->format('H:i:s') <= (strlen($stop->window_to) === 5 ? $stop->window_to.':00' : $stop->window_to);
        }
        if ($stop->planned_arrival_at && $stop->arrived_at) {
            return $stop->arrived_at->lte($stop->planned_arrival_at->copy()->addMinutes(30));
        }

        return true;
    }
}
