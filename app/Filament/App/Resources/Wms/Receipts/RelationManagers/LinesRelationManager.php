<?php

namespace App\Filament\App\Resources\Wms\Receipts\RelationManagers;

use App\Models\Wms\ReceiptLine;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\StockException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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
        return __('Sətirlər');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('receipts.view');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $blind = fn () => $this->getOwnerRecord()->blind && $this->getOwnerRecord()->isOpen();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('item'))
            ->columns([
                TextColumn::make('item.sku')->label('SKU'),
                TextColumn::make('item.name')->label(__('Məhsul'))->limit(40),
                TextColumn::make('expected_qty')->label(__('Gözlənilən'))->numeric(3)->hidden($blind),
                TextColumn::make('received_qty')->label(__('Qəbul edilib'))->numeric(3)
                    ->color(fn (ReceiptLine $record) => ! $blind() && $record->expected_qty > 0 && abs($record->received_qty - $record->expected_qty) > 0.0005 ? 'warning' : null),
                TextColumn::make('damaged_qty')->label(__('Zədəli'))->numeric(3)->color(fn ($state) => $state > 0 ? 'danger' : null),
                TextColumn::make('lot_no')->label(__('Partiya'))->placeholder('—'),
                TextColumn::make('expiry_date')->label(__('Son istifadə'))->date('d.m.Y')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('receive')->label(__('Qəbul et'))->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn () => $this->getOwnerRecord()->isOpen() && Gate::allows('receipts.receive'))
                    ->schema([
                        TextInput::make('qty')->label(__('Sağlam miqdar'))->numeric()->required()->minValue(0)->default(0),
                        TextInput::make('damaged')->label(__('Zədəli miqdar'))->numeric()->minValue(0)->default(0),
                        TextInput::make('lot_no')->label(__('Partiya'))->maxLength(60)
                            ->default(fn (ReceiptLine $record) => $record->lot_no),
                        DatePicker::make('expiry_date')->label(__('Son istifadə'))
                            ->default(fn (ReceiptLine $record) => $record->expiry_date),
                    ])
                    ->action(function (ReceiptLine $record, array $data) {
                        try {
                            app(ReceivingService::class)->receiveLine($record, (float) $data['qty'], (float) ($data['damaged'] ?? 0),
                                $data['lot_no'] ?: null, $data['expiry_date'] ?? null, auth()->id());
                            Notification::make()->success()->title(__('Qəbul qeydə alındı'))->send();
                        } catch (StockException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                        }
                    }),
            ])
            ->paginated(false);
    }
}
