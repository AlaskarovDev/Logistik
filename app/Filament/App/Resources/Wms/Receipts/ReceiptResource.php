<?php

namespace App\Filament\App\Resources\Wms\Receipts;

use App\Filament\App\Resources\Wms\Receipts\Pages\CreateReceipt;
use App\Filament\App\Resources\Wms\Receipts\Pages\EditReceipt;
use App\Filament\App\Resources\Wms\Receipts\Pages\ListReceipts;
use App\Filament\App\Resources\Wms\Receipts\Pages\ViewReceipt;
use App\Filament\App\Resources\Wms\Receipts\RelationManagers\LinesRelationManager;
use App\Filament\App\Resources\Wms\Receipts\RelationManagers\TasksRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Item;
use App\Models\Warehouse;
use App\Models\Wms\Receipt;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ReceiptResource extends TenantResource
{
    protected static ?string $model = Receipt::class;

    protected static string $permission = 'receipts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getModelLabel(): string
    {
        return __('Qəbul sənədi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Qəbul (inbound)');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('warehouse')->withCount('lines');
    }

    public static function canEdit(Model $record): bool
    {
        return $record->status === 'expected' && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return false; // receipts are cancelled, never deleted
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_map(fn ($label) => __($label), Receipt::STATUSES);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'expected' => 'gray', 'receiving' => 'warning', 'received' => 'info', 'closed' => 'success', default => 'danger',
        };
    }

    public static function itemSelect(string $name = 'item_id'): Select
    {
        return Select::make($name)->label(__('Məhsul'))->required()->searchable()
            ->getSearchResultsUsing(fn (string $search) => Item::query()->where('is_active', true)
                ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', $search))
                ->limit(50)->get()->mapWithKeys(fn ($i) => [$i->id => "{$i->sku} — {$i->name}"]))
            ->getOptionLabelUsing(fn ($value) => ($i = Item::find($value)) ? "{$i->sku} — {$i->name}" : null);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('warehouse_id')->label(__('Anbar'))->required()
                    ->options(fn () => Warehouse::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                TextInput::make('supplier_name')->label(__('Təchizatçı'))->maxLength(255),
                TextInput::make('supplier_document')->label(__('Təchizatçı sənədi'))->maxLength(60),
                DatePicker::make('expected_at')->label(__('Gözlənilən tarix'))->default(today()),
                Toggle::make('blind')->label(__('Kor qəbul (gözlənilən miqdar göstərilmir)'))->inline(false),
                Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
            Section::make(__('Sətirlər'))->schema([
                Repeater::make('lines')->hiddenLabel()
                    ->schema([
                        static::itemSelect()->columnSpan(3),
                        TextInput::make('expected_qty')->label(__('Gözlənilən miqdar'))->numeric()->required()->minValue(0),
                        TextInput::make('lot_no')->label(__('Partiya'))->maxLength(60),
                        DatePicker::make('expiry_date')->label(__('Son istifadə')),
                    ])
                    ->columns(6)->minItems(1)->defaultItems(1)->addActionLabel(__('Sətir əlavə et')),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->weight('bold')
                    ->description(fn (Receipt $record) => $record->external_id ? "{$record->source}: {$record->external_id}" : null),
                TextColumn::make('supplier_name')->label(__('Təchizatçı'))->searchable()->placeholder('—'),
                TextColumn::make('warehouse.name')->label(__('Anbar')),
                TextColumn::make('expected_at')->label(__('Gözlənilir'))->date('d.m.Y')->sortable(),
                TextColumn::make('lines_count')->label(__('Sətir')),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => static::statusColor($state))
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
                TextColumn::make('received_at')->label(__('Qəbul edilib'))->dateTime('d.m.Y H:i')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(static::statusOptions())->multiple(),
                SelectFilter::make('warehouse_id')->label(__('Anbar'))->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getRelations(): array
    {
        return [LinesRelationManager::class, TasksRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceipts::route('/'),
            'create' => CreateReceipt::route('/create'),
            'view' => ViewReceipt::route('/{record}'),
            'edit' => EditReceipt::route('/{record}/edit'),
        ];
    }
}
