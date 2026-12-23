<?php

namespace App\Filament\App\Resources\Wms\Waves\Pages;

use App\Filament\App\Resources\Wms\Waves\WaveResource;
use App\Models\Wms\Package;
use App\Models\Wms\PickList;
use App\Models\Wms\Wave;
use App\Services\Wms\PackingService;
use App\Services\Wms\StockException;
use App\Services\Wms\WaveService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** @property Wave $record */
class ViewWave extends ViewRecord
{
    protected static string $resource = WaveResource::class;

    protected string $view = 'filament.app.wms.wave';

    private ?Collection $groups = null;

    public function getTitle(): string
    {
        return __('Yığım dalğası').' '.$this->record->number;
    }

    public function groups(): Collection
    {
        return $this->groups ??= app(WaveService::class)->view($this->record);
    }

    /** @return Collection<int, PickList> */
    public function lists(): Collection
    {
        return $this->record->pickLists()->with(['trip.vehicle', 'trip.driver'])->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('labels')->label(__('Etiketləri yarat və çap et'))->icon(Heroicon::OutlinedTag)
                ->visible(fn () => Gate::allows('picking.execute'))
                ->action(function () {
                    try {
                        foreach ($this->lists()->where('status', '!=', 'cancelled') as $list) {
                            app(PackingService::class)->packAll($list, auth()->id());
                        }
                    } catch (StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }
                    $trips = $this->lists()->pluck('trip_id');
                    if (! Package::query()->whereHas('order', fn ($q) => $q->whereIn('trip_id', $trips))->exists()) {
                        Notification::make()->warning()->title(__('Etiket üçün sifariş yoxdur.'))->send();

                        return;
                    }
                    $this->js('window.open('.json_encode(route('packages.labels', ['wave' => $this->record->id])).", '_blank')");
                }),
            Action::make('print')->label(__('Çap'))->icon(Heroicon::OutlinedPrinter)->color('gray')->alpineClickHandler('window.print()'),
        ];
    }

    public function pickGroupAction(): Action
    {
        return Action::make('pickGroup')->label(__('Yığıldı'))->icon(Heroicon::OutlinedCheck)->color('success')->size('sm')
            ->visible(fn () => Gate::allows('picking.execute'))
            ->schema([
                TextInput::make('qty')->label(__('Yığılan miqdar (bütün reyslər)'))->numeric()->required()->minValue(0)
                    ->helperText(__('Az yazsanız, çatışmayan hissə ən gec çıxan reysdən tutulur.')),
            ])
            ->fillForm(fn (array $arguments) => ['qty' => ($g = $this->groups()->firstWhere('key', $arguments['key'] ?? '')) ? round($g['qty'] - $g['done'], 3) : 0])
            ->action(function (array $data, array $arguments) {
                try {
                    app(WaveService::class)->pick($this->record, (string) ($arguments['key'] ?? ''), (float) $data['qty'], auth()->id());
                    Notification::make()->success()->title(__('Yığım qeydə alındı'))->send();
                } catch (StockException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
                $this->groups = null;
            });
    }
}
