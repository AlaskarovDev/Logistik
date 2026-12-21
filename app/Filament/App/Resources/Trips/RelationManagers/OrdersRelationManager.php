<?php

namespace App\Filament\App\Resources\Trips\RelationManagers;

use App\Enums\OrderType;
use App\Filament\App\Pages\GroupBuilder;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Trips\TripResource;
use App\Filament\App\Resources\Zones\ZoneResource;
use App\Integrations\ErpSyncService;
use App\Models\Order;
use App\Models\TripStop;
use App\Services\Routing\PlanningService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Orders of a trip in document terms (Sənəd № / Təhvil-təslim sənədi №), like the legacy group page. */
class OrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Sifarişlər').' ('.$ownerRecord->orders_count.')';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('trips.view');
    }

    private function editable(): bool
    {
        return $this->getOwnerRecord()->status->isEditable() && Gate::allows('trips.plan');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'tripStop'])
                ->orderBy(TripStop::query()->select('sequence')->whereColumn('trip_stops.id', 'orders.trip_stop_id'))
                ->orderBy('orders.id'))
            ->columns([
                TextColumn::make('tripStop.sequence')->label('#')->weight('bold'),
                TextColumn::make('type')->label(__('Tip'))->badge()
                    ->formatStateUsing(fn (OrderType $state) => $state === OrderType::Return ? __('Qaytarma') : __('Sifariş'))
                    ->color(fn (OrderType $state) => $state === OrderType::Return ? 'warning' : 'success'),
                TextColumn::make('number')->label(__('Sənəd №'))->fontFamily('mono')->searchable()
                    ->url(fn (Order $record) => OrderResource::getUrl('view', ['record' => $record])),
                TextColumn::make('waybill_no')->label(__('Təhvil-təslim sənədi №'))->fontFamily('mono')->color('success')->searchable()
                    ->placeholder(fn (Order $record) => $record->type === OrderType::Return ? '—' : __('yoxdur')),
                TextColumn::make('order_date')->label(__('Tarix'))->date('d.m.Y'),
                TextColumn::make('customer.name')->label(__('Müştəri'))->wrap()->searchable()
                    ->description(fn (Order $record) => $record->customer?->code),
                TextColumn::make('salesman_code')->label(__('Sat. nüm.'))->placeholder('—'),
                TextColumn::make('customer.district')->label(__('Rayon'))->placeholder('—'),
                TextColumn::make('visit')->label(__('Ziyarət'))
                    ->getStateUsing(fn (Order $record) => collect($record->customer?->delivery_days ?? [])->sort()->map(fn ($d) => ZoneResource::DAYS[$d] ?? $d)->implode(' ') ?: null)
                    ->placeholder('—'),
                TextColumn::make('total_weight_kg')->label(__('Çəki'))->numeric(1)->alignEnd()->suffix(' kq')
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->numeric(1)->suffix(' kq')),
                TextColumn::make('total_volume_m3')->label(__('Həcm'))->numeric(3)->alignEnd()->toggleable(),
                TextColumn::make('total_boxes')->label(__('Qutu'))->numeric(0)->alignEnd()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->numeric(0)),
                TextColumn::make('total_amount')->label(__('Məbləğ'))->numeric(2)->alignEnd(),
                TextColumn::make('status')->label(__('Status'))->badge(),
            ])
            ->headerActions([
                Action::make('add')->label(__('Sifariş əlavə et'))->icon(Heroicon::OutlinedPlus)
                    ->visible(fn () => $this->editable())
                    ->url(fn () => GroupBuilder::getUrl(['add_to' => $this->getOwnerRecord()->id])),
                Action::make('refreshWaybills')->label(__('Təhvil-təslim sənədlərini yenilə'))->icon(Heroicon::OutlinedArrowPath)->color('success')
                    ->visible(fn () => Gate::allows('trips.view'))
                    ->action(fn () => $this->refreshWaybills()),
                Action::make('removed')->label(__('Silinmişlər'))->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->badge(fn () => $this->getOwnerRecord()->removedOrders()->count() ?: null)
                    ->modalHeading(__('Qrupdan çıxarılmış sifarişlər'))
                    ->modalContent(fn () => view('filament.app.trip-removed-orders', [
                        'rows' => $this->getOwnerRecord()->removedOrders()->with('remover')->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Bağla')),
                Action::make('export')->label(__('İxrac'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                    ->action(fn () => $this->exportCsv()),
            ])
            ->recordActions([
                Action::make('remove')->label(__('Çıxar'))->icon(Heroicon::OutlinedMinusCircle)->color('danger')->iconButton()
                    ->visible(fn (Order $record) => $this->editable() && ($this->getOwnerRecord()->status->value === 'draft' || blank($record->waybill_no)))
                    ->requiresConfirmation()
                    ->modalHeading(fn (Order $record) => __('":n" qrupdan çıxarılsın?', ['n' => $record->number]))
                    ->schema([TextInput::make('note')->label(__('Səbəb (istəyə bağlı)'))->maxLength(500)])
                    ->action(fn (Order $record, array $data) => TripResource::run(__('Sifariş qrupdan çıxarıldı'),
                        fn (PlanningService $p) => $p->removeOrder($record, $data['note'] ?? null))),
            ])
            ->paginated(false);
    }

    private function refreshWaybills(): void
    {
        $trip = $this->getOwnerRecord();
        try {
            $stats = app(ErpSyncService::class)->refreshWaybills($trip->orders()->where('type', '!=', OrderType::Return->value)->get());
        } catch (Throwable $e) {
            Notification::make()->danger()->title(__('ERP ilə əlaqə alınmadı'))->body($e->getMessage())->send();

            return;
        }

        if (! $stats['supported']) {
            Notification::make()->warning()->title(__('Təhvil-təslim sənədi nömrələrini təqdim edən aktiv ERP bağlantısı yoxdur.'))
                ->body(__('Nömrələr API ilə də göndərilə bilər: POST /api/v1/orders/waybills'))->send();

            return;
        }

        Notification::make()->success()->title(__('Təhvil-təslim sənədləri yeniləndi'))
            ->body(__(':m tapıldı, :x tapılmadı', ['m' => $stats['matched'], 'x' => $stats['missing']]))->send();
    }

    private function exportCsv(): StreamedResponse
    {
        $trip = $this->getOwnerRecord();
        $orders = $trip->orders()->with(['customer', 'tripStop'])->get()->sortBy(fn (Order $o) => [$o->tripStop?->sequence ?? 9999, $o->id]);

        return response()->streamDownload(function () use ($orders) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['#', 'Tip', 'Sənəd №', 'Təhvil-təslim sənədi №', 'Tarix', 'Müştəri kodu', 'Müştəri', 'Sat. nüm.', 'Rayon', 'Ziyarət', 'Çəki', 'Həcm', 'Qutu', 'Məbləğ'], ';');
            foreach ($orders as $o) {
                fputcsv($out, [
                    $o->tripStop?->sequence, $o->type === OrderType::Return ? 'Qaytarma' : 'Sifariş', $o->number, $o->waybill_no,
                    $o->order_date?->format('d.m.Y'), $o->customer?->code, $o->customer?->name, $o->salesman_code, $o->customer?->district,
                    collect($o->customer?->delivery_days ?? [])->sort()->implode(''),
                    $o->total_weight_kg, $o->total_volume_m3, $o->total_boxes, (float) $o->total_amount,
                ], ';');
            }
            fclose($out);
        }, "{$trip->number}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
