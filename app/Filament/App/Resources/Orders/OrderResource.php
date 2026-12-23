<?php

namespace App\Filament\App\Resources\Orders;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Filament\App\Resources\Orders\Pages\CreateOrder;
use App\Filament\App\Resources\Orders\Pages\EditOrder;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Filament\Support\TenantResource;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Orders\InvalidTransitionException;
use App\Services\Orders\OrderService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class OrderResource extends TenantResource
{
    protected static ?string $model = Order::class;

    protected static string $permission = 'orders';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getModelLabel(): string
    {
        return __('Sifariş');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Sifarişlər');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Order::query()->status(OrderStatus::New)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function canEdit(Model $record): bool
    {
        return $record->status->isEditable() && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Sifariş'))
                ->columns(3)
                ->schema([
                    Select::make('customer_id')->label(__('Müştəri'))->required()->searchable()
                        ->getSearchResultsUsing(fn (string $search) => Customer::query()->where('is_active', true)
                            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                            ->limit(50)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->code} — {$c->name}"]))
                        ->getOptionLabelUsing(fn ($value) => ($c = Customer::find($value)) ? "{$c->code} — {$c->name}" : null)
                        ->columnSpan(2),
                    Select::make('warehouse_id')->label(__('Anbar'))
                        ->options(fn () => Warehouse::query()->where('is_active', true)->pluck('name', 'id')),
                    Select::make('type')->label(__('Növ'))->options(OrderType::class)->default(OrderType::Delivery->value)->required(),
                    DatePicker::make('delivery_date')->label(__('Çatdırılma tarixi'))->default(now()->addDay())->required(),
                    Select::make('payment_method')->label(__('Ödəniş'))->options(PaymentMethod::class)->default(PaymentMethod::Credit->value)->required(),
                    TimePicker::make('window_from')->label(__('Vaxt aralığı: başlanğıc'))->seconds(false),
                    TimePicker::make('window_to')->label(__('Vaxt aralığı: son'))->seconds(false),
                    TextInput::make('priority')->label(__('Prioritet'))->numeric()->default(0)->minValue(-100)->maxValue(100),
                    TextInput::make('delivery_fee')->label(__('Çatdırılma haqqı'))->numeric()->minValue(0)
                        ->placeholder(__('tarif üzrə avtomatik'))->visible(fn () => Gate::allows('costs.view'))->disabled(fn () => ! Gate::allows('costs.manage')),
                    Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
                ])->columnSpanFull(),
            Section::make(__('Sətirlər'))
                ->schema([
                    Repeater::make('lines')->hiddenLabel()
                        ->schema([
                            Select::make('item_id')->label(__('Məhsul'))->searchable()->required()
                                ->getSearchResultsUsing(fn (string $search) => Item::query()->where('is_active', true)
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', $search))
                                    ->limit(50)->get()->mapWithKeys(fn ($i) => [$i->id => "{$i->sku} — {$i->name}"]))
                                ->getOptionLabelUsing(fn ($value) => ($i = Item::find($value)) ? "{$i->sku} — {$i->name}" : null)
                                ->live()
                                ->afterStateUpdated(function (?string $state, Set $set) {
                                    $item = $state ? Item::find($state) : null;
                                    $set('unit', $item?->unit);
                                    $set('unit_price', $item?->price !== null ? (float) $item->price : 0);
                                })
                                ->columnSpan(3),
                            TextInput::make('unit')->label(__('Vahid'))->maxLength(20),
                            TextInput::make('quantity')->label(__('Miqdar'))->numeric()->required()->gt(0),
                            TextInput::make('unit_price')->label(__('Qiymət'))->numeric()->minValue(0)->default(0),
                        ])
                        ->columns(6)
                        ->minItems(1)
                        ->defaultItems(1)
                        ->addActionLabel(__('Sətir əlavə et'))
                        ->reorderable(false),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->sortable()
                    ->description(fn (Order $o) => $o->external_id ? "{$o->source}: {$o->external_id}" : null),
                TextColumn::make('customer.name')->label(__('Müştəri'))->searchable()->limit(40)
                    ->description(fn (Order $o) => $o->customer?->code),
                TextColumn::make('status')->label(__('Status'))->badge()->sortable(),
                TextColumn::make('delivery_date')->label(__('Çatdırılma'))->date('d.m.Y')->sortable(),
                TextColumn::make('zone.name')->label(__('Zona'))->badge()->color('gray')->toggleable(),
                TextColumn::make('type')->label(__('Növ'))->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_amount')->label(__('Məbləğ'))->numeric(2)->sortable()->alignEnd(),
                TextColumn::make('total_weight_kg')->label(__('Çəki, kq'))->numeric(1)->alignEnd()->toggleable(),
                TextColumn::make('payment_method')->label(__('Ödəniş'))->badge()->color('gray')->toggleable(),
                TextColumn::make('created_at')->label(__('Daxil olub'))->dateTime('d.m.Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(OrderStatus::class)->multiple(),
                SelectFilter::make('zone_id')->label(__('Zona'))->options(fn () => Zone::query()->pluck('name', 'id')),
                SelectFilter::make('warehouse_id')->label(__('Anbar'))->options(fn () => Warehouse::query()->pluck('name', 'id')),
                SelectFilter::make('source')->label(__('Mənbə'))
                    ->options(fn () => Order::query()->distinct()->pluck('source', 'source')->all()),
                Filter::make('delivery_date')
                    ->schema([
                        Grid::make(2)->schema([
                            DatePicker::make('from')->label(__('Çatdırılma: başlanğıc')),
                            DatePicker::make('until')->label(__('Çatdırılma: son')),
                        ]),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('delivery_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('delivery_date', '<=', $d))),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('reschedule')->label(__('Çatdırılma tarixini dəyiş'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->visible(fn () => static::canPermission('update'))
                    ->schema([DatePicker::make('delivery_date')->label(__('Yeni tarix'))->required()])
                    ->action(function (Collection $records, array $data) {
                        $n = $records->filter(fn (Order $o) => $o->status->isEditable())
                            ->each(fn (Order $o) => $o->update(['delivery_date' => $data['delivery_date']]))->count();
                        Notification::make()->success()->title(__(':n sifariş yeniləndi', ['n' => $n]))->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('cancel')->label(__('Ləğv et'))->color('danger')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->requiresConfirmation()
                    ->visible(fn () => static::canPermission('cancel'))
                    ->action(fn (Collection $records) => static::bulkTransition($records, OrderStatus::Cancelled))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function bulkTransition(Collection $records, OrderStatus $to): void
    {
        $ok = 0;
        $failed = 0;
        foreach ($records as $order) {
            try {
                app(OrderService::class)->transition($order, $to);
                $ok++;
            } catch (InvalidTransitionException) {
                $failed++;
            }
        }

        Notification::make()
            ->title(__(':ok sifariş yeniləndi, :f sifariş üçün keçid mümkün olmadı', ['ok' => $ok, 'f' => $failed]))
            ->{$failed ? 'warning' : 'success'}()
            ->send();
    }

    /** Header actions shared by the view page. */
    public static function lifecycleActions(): array
    {
        return [
            Action::make('cancel')->label(__('Ləğv et'))->color('danger')->icon(Heroicon::OutlinedXCircle)
                ->requiresConfirmation()
                ->schema([Textarea::make('note')->label(__('Səbəb'))->rows(2)])
                ->visible(fn (Order $record) => static::canPermission('cancel') && $record->status->canTransitionTo(OrderStatus::Cancelled))
                ->action(fn (Order $record, array $data) => app(OrderService::class)->transition($record, OrderStatus::Cancelled, ['note' => $data['note'] ?? null])),
            Action::make('backToPool')->label(__('Planlamaya qaytar'))->icon(Heroicon::OutlinedArrowUturnLeft)
                ->requiresConfirmation()
                ->visible(fn (Order $record) => static::canPermission('update') && $record->status === OrderStatus::Failed)
                ->action(fn (Order $record) => app(OrderService::class)->transition($record, OrderStatus::New, ['note' => 're-dispatch'])),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
        ];
    }

    /** Converts the web form state into the payload format OrderService accepts. */
    public static function toPayload(array $data): array
    {
        $customer = Customer::query()->findOrFail($data['customer_id']);
        $items = Item::query()->whereIn('id', collect($data['lines'] ?? [])->pluck('item_id'))->get()->keyBy('id');

        return [
            'customer_code' => $customer->code,
            'warehouse_code' => isset($data['warehouse_id']) ? Warehouse::query()->whereKey($data['warehouse_id'])->value('code') : null,
            'type' => $data['type'] instanceof OrderType ? $data['type']->value : $data['type'],
            'delivery_date' => $data['delivery_date'] ?? null,
            'window_from' => isset($data['window_from']) ? substr($data['window_from'], 0, 5) : null,
            'window_to' => isset($data['window_to']) ? substr($data['window_to'], 0, 5) : null,
            'payment_method' => $data['payment_method'] instanceof PaymentMethod ? $data['payment_method']->value : $data['payment_method'],
            'priority' => (int) ($data['priority'] ?? 0),
            'notes' => $data['notes'] ?? null,
            // Absent for users who may not see fees: the stored one is kept.
            ...(array_key_exists('delivery_fee', $data) ? ['delivery_fee' => filled($data['delivery_fee']) ? (float) $data['delivery_fee'] : null] : []),
            'lines' => collect($data['lines'] ?? [])->values()->map(fn ($line) => [
                'sku' => $items[$line['item_id']]->sku ?? null,
                'name' => $items[$line['item_id']]->name ?? null,
                'unit' => $line['unit'] ?? null,
                'quantity' => (float) $line['quantity'],
                'unit_price' => (float) ($line['unit_price'] ?? 0),
            ])->all(),
        ];
    }
}
