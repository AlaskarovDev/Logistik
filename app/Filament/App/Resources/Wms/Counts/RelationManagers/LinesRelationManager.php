<?php

namespace App\Filament\App\Resources\Wms\Counts\RelationManagers;

use App\Models\Wms\CountLine;
use App\Services\Wms\CountService;
use App\Services\Wms\StockException;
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

class LinesRelationManager extends RelationManager
{
    protected static string $relationship = 'lines';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Sayım sətirləri');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('counts.view');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $hideExpected = fn () => $this->getOwnerRecord()->blind && $this->getOwnerRecord()->status === 'counting';

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['location', 'item', 'lot']))
            ->columns([
                TextColumn::make('location.code')->label(__('Yer'))->sortable()->searchable(),
                TextColumn::make('item.name')->label(__('Məhsul'))->searchable()->limit(35)
                    ->description(fn (CountLine $record) => $record->item?->sku),
                TextColumn::make('lot.lot_no')->label(__('Partiya'))->placeholder('—'),
                TextColumn::make('expected_qty')->label(__('Gözlənilən'))->numeric(3)->hidden($hideExpected),
                TextColumn::make('counted_qty')->label(__('Sayılan'))->numeric(3)->placeholder('—'),
                TextColumn::make('difference')->label(__('Fərq'))->hidden($hideExpected)
                    ->getStateUsing(fn (CountLine $record) => $record->difference())
                    ->color(fn ($state) => $state === null || abs($state) < 0.0005 ? null : 'danger'),
                TextColumn::make('counted_at')->label(__('Vaxt'))->dateTime('d.m H:i')->placeholder('—')->toggleable(),
            ])
            ->recordActions([
                Action::make('count')->label(__('Say'))->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn () => $this->getOwnerRecord()->status === 'counting' && Gate::allows('counts.execute'))
                    ->schema([TextInput::make('qty')->label(__('Sayılan miqdar'))->numeric()->required()->minValue(0)])
                    ->action(function (CountLine $record, array $data) {
                        try {
                            app(CountService::class)->count($this->getOwnerRecord(), $record->location, $record->item, (float) $data['qty'], $record->lot_id, auth()->id());
                        } catch (StockException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                        }
                    }),
            ])
            ->defaultSort('id');
    }
}
