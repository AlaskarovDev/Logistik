<?php

namespace App\Filament\App\Resources\Wms\Counts\Pages;

use App\Filament\App\Resources\Wms\Counts\CountSessionResource;
use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use App\Models\Item;
use App\Models\Wms\CountSession;
use App\Models\Wms\Location;
use App\Services\Wms\CountService;
use App\Services\Wms\StockException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** @property CountSession $record */
class ViewCountSession extends ViewRecord
{
    protected static string $resource = CountSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addItem')->label(__('Məhsul əlavə et'))->icon(Heroicon::OutlinedPlus)->color('gray')
                ->visible(fn () => $this->record->status === 'counting' && Gate::allows('counts.execute'))
                ->schema([
                    Select::make('location_id')->label(__('Yer'))->required()->searchable()
                        ->options(fn () => Location::query()->where('warehouse_id', $this->record->warehouse_id)->where('is_active', true)->orderBy('code')->pluck('code', 'id')),
                    ReceiptResource::itemSelect(),
                    TextInput::make('qty')->label(__('Sayılan miqdar'))->numeric()->required()->minValue(0),
                ])
                ->action(function (array $data) {
                    try {
                        app(CountService::class)->count($this->record, Location::query()->findOrFail($data['location_id']),
                            Item::query()->findOrFail($data['item_id']), (float) $data['qty'], null, auth()->id());
                        Notification::make()->success()->title(__('Əlavə edildi'))->send();
                    } catch (StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
            Action::make('complete')->label(__('Sayımı tamamla'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                ->visible(fn () => $this->record->status === 'counting' && Gate::allows('counts.manage'))
                ->requiresConfirmation()
                ->modalDescription(__('Fərqlər stok düzəlişi kimi yazılacaq.'))
                ->schema([Toggle::make('zero_uncounted')->label(__('Sayılmamış sətirləri sıfır hesab et'))])
                ->action(function (array $data) {
                    try {
                        $n = app(CountService::class)->complete($this->record, auth()->id(), (bool) ($data['zero_uncounted'] ?? false));
                        Notification::make()->success()->title(__('Sayım tamamlandı: :n düzəliş', ['n' => $n]))->send();
                    } catch (StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                    $this->record->refresh();
                }),
            Action::make('cancel')->label(__('Ləğv et'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn () => $this->record->status === 'counting' && Gate::allows('counts.manage'))
                ->requiresConfirmation()
                ->action(function () {
                    $this->record->forceFill(['status' => 'cancelled'])->save();
                    Notification::make()->success()->title(__('Sayım ləğv edildi'))->send();
                }),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->label(__('Nömrə'))->weight('bold'),
                TextEntry::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state) => CountSessionResource::statusOptions()[$state] ?? $state),
                TextEntry::make('warehouse.name')->label(__('Anbar')),
                TextEntry::make('blind')->label(__('Kor sayım'))->formatStateUsing(fn ($state) => $state ? __('Bəli') : __('Xeyr')),
                TextEntry::make('notes')->label(__('Qeyd'))->placeholder('—')->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }
}
