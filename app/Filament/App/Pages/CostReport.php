<?php

namespace App\Filament\App\Pages;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Services\Costs\TripEconomics;
use App\Support\Spreadsheet;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

/** Cost, delivery income and profit of trips in a period, grouped as asked. */
class CostReport extends Page
{
    private const MAX_DAYS = 92;

    private const SUMS = ['km', 'stops', 'goods', 'fees', 'fuel', 'vehicle', 'driver', 'expenses', 'total', 'profit'];

    protected string $view = 'filament.app.pages.cost-report';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 72;

    public string $from = '';

    public string $until = '';

    public string $groupBy = 'trip';

    private ?Collection $rows = null;

    public static function getNavigationLabel(): string
    {
        return __('Xərc və mənfəət');
    }

    public function getTitle(): string
    {
        return __('Xərc və mənfəət');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('costs.view');
    }

    public function mount(): void
    {
        $this->from = today()->startOfMonth()->toDateString();
        $this->until = today()->toDateString();
    }

    /** @return array<string, string> */
    public function groups(): array
    {
        return ['trip' => __('Reys'), 'vehicle' => __('Maşın'), 'driver' => __('Sürücü'), 'region' => __('Region'), 'day' => __('Gün')];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(): array
    {
        $parse = function (string $value, Carbon $default): Carbon {
            try {
                return $value !== '' ? Carbon::parse($value)->startOfDay() : $default;
            } catch (Throwable) {
                return $default;
            }
        };
        $until = $parse($this->until, today());
        $from = $parse($this->from, $until->copy()->startOfMonth());

        return [$from->max($until->copy()->subDays(self::MAX_DAYS)), $until];
    }

    /** @return Collection<int, array<string, mixed>> */
    public function rows(): Collection
    {
        return $this->rows ??= $this->buildRows();
    }

    private function buildRows(): Collection
    {
        [$from, $until] = $this->period();
        $economics = app(TripEconomics::class);
        $group = array_key_exists($this->groupBy, $this->groups()) ? $this->groupBy : 'trip';

        return Trip::query()->with(['vehicle', 'driver', 'region', 'expenses'])
            ->whereDate('planned_date', '>=', $from->toDateString())->whereDate('planned_date', '<=', $until->toDateString())
            ->whereNotIn('status', [TripStatus::Cancelled->value, TripStatus::Draft->value])
            ->orderBy('planned_date')->orderBy('number')->get()
            ->map(fn (Trip $t) => ['trip' => $t, 'e' => $economics->for($t)])
            ->groupBy(fn (array $r) => match ($group) {
                'vehicle' => $r['trip']->vehicle?->plate ?? '—',
                'driver' => $r['trip']->driver?->name ?? '—',
                'region' => $r['trip']->region?->name ?? '—',
                'day' => $r['trip']->planned_date->format('d.m.Y'),
                default => $r['trip']->number,
            })
            ->map(fn (Collection $items, string $label) => $this->sum($label, $items->pluck('e')) + [
                'trips' => $items->count(),
                'trip_id' => $group === 'trip' ? $items->first()['trip']->id : null,
                'note' => $group === 'trip' ? trim($items->first()['trip']->planned_date->format('d.m.Y').' · '.($items->first()['trip']->vehicle?->plate ?? ''), ' ·') : null,
            ])
            ->when($group !== 'day' && $group !== 'trip', fn ($c) => $c->sortByDesc('total'))
            ->values();
    }

    public function totals(): array
    {
        return $this->sum(__('Cəmi'), $this->rows()) + ['trips' => $this->rows()->sum('trips')];
    }

    /** @return array<string, mixed> */
    private function sum(string $label, Collection $rows): array
    {
        $sums = ['label' => $label];
        foreach (self::SUMS as $key) {
            $sums[$key] = round($rows->sum($key), 2);
        }

        return $sums + [
            'per_stop' => $sums['stops'] > 0 ? round($sums['total'] / $sums['stops'], 2) : null,
            'pct_of_goods' => $sums['goods'] > 0 ? round($sums['total'] / $sums['goods'] * 100, 2) : null,
            'missing' => $rows->flatMap(fn ($r) => $r['missing'])->unique()->values()->all(),
            'estimate' => $rows->contains(fn ($r) => $r['estimate']),
        ];
    }

    public function export(): BinaryFileResponse
    {
        abort_unless(static::canAccess(), 403);

        $path = tempnam(sys_get_temp_dir(), 'cost').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues([$this->groups()[$this->groupBy] ?? __('Reys'), __('Reys sayı'), __('km'), __('Dayanacaq'), __('Malın məbləği'), __('Çatdırılma haqqı'),
            __('Yanacaq'), __('Maşın'), __('Sürücü'), __('Əlavə xərc'), __('Cəmi xərc'), __('Mənfəət'), __('1 dayanacaq'), __('Xərc / mal, %'), __('Çatışmayan məlumat')]));
        foreach ([...$this->rows(), $this->totals()] as $r) {
            $writer->addRow(Row::fromValues([Spreadsheet::safe($r['label']), $r['trips'], $r['km'], $r['stops'], $r['goods'], $r['fees'],
                $r['fuel'], $r['vehicle'], $r['driver'], $r['expenses'], $r['total'], $r['profit'], $r['per_stop'], $r['pct_of_goods'], implode(', ', $r['missing'])]));
        }
        $writer->close();
        [$from, $until] = $this->period();

        return response()->download($path, "xerc-menfeet-{$from->toDateString()}-{$until->toDateString()}.xlsx")->deleteFileAfterSend();
    }
}
