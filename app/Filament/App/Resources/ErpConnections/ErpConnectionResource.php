<?php

namespace App\Filament\App\Resources\ErpConnections;

use App\Filament\App\Resources\ErpConnections\Pages\CreateErpConnection;
use App\Filament\App\Resources\ErpConnections\Pages\EditErpConnection;
use App\Filament\App\Resources\ErpConnections\Pages\ListErpConnections;
use App\Filament\Support\TenantResource;
use App\Integrations\ErpSyncService;
use App\Integrations\Logo\LogoConnector;
use App\Integrations\OneC\OneCConnector;
use App\Jobs\SyncErpConnection;
use App\Models\ErpConnection;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use Throwable;
use UnitEnum;

class ErpConnectionResource extends TenantResource
{
    protected static ?string $model = ErpConnection::class;

    protected static string $permission = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 5;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('ERP bağlantısı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ERP bağlantıları');
    }

    public static function form(Schema $schema): Schema
    {
        $logo = fn (Get $get) => $get('driver') === 'logo_sql';
        $onec = fn (Get $get) => $get('driver') === 'onec_odata';

        return $schema->components([
            Section::make()->columns(3)->schema([
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                Select::make('driver')->label(__('ERP'))->options(ErpConnection::DRIVERS)->required()->live()
                    ->disabledOn('edit'),
                TextInput::make('source')->label(__('Mənbə kodu'))->required()->regex('/^[a-z0-9_\-]{1,40}$/')
                    ->default(fn (Get $get) => $get('driver') === 'onec_odata' ? '1c' : 'logo')
                    ->helperText(__('Bu ERP-dən gələn qeydlər bununla işarələnir (API açarının mənbəyi ilə eyni olmalıdır).'))
                    ->unique(table: 'erp_connections', column: 'source', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                CheckboxList::make('sync_entities')->label(__('Sinxronlaşdırılacaq'))->options(ErpConnection::ENTITIES)
                    ->default(array_keys(ErpConnection::ENTITIES))->columns(3)->columnSpan(2),
                TextInput::make('interval_minutes')->label(__('İnterval (dəq)'))->numeric()->minValue(1)->maxValue(1440)->default(15),
                Toggle::make('push_results')->label(__('Çatdırılma nəticəsini ERP-yə yaz'))
                    ->helperText(__('Logo üçün "Geri yazma sorğusu", 1C üçün webhook istifadə olunur.')),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true),
            ])->columnSpanFull(),

            Section::make(__('Logo — MSSQL bağlantısı'))->visible($logo)->columns(3)->schema([
                TextInput::make('settings.host')->label(__('Server (host)'))->required($logo),
                TextInput::make('settings.port')->label(__('Port'))->numeric()->default(1433),
                TextInput::make('settings.database')->label(__('Baza'))->required($logo),
                TextInput::make('settings.username')->label(__('İstifadəçi'))->required($logo),
                TextInput::make('settings.password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')
                    ->required(fn (string $operation, Get $get) => $operation === 'create' && $get('driver') === 'logo_sql')
                    ->dehydrated(fn (?string $state) => filled($state))
                    ->helperText(fn (string $operation) => $operation === 'edit' ? __('Dəyişmək istəmirsinizsə boş saxlayın.') : null),
                Toggle::make('settings.trust_server_certificate')->label(__('Server sertifikatına etibar et'))->default(true)->inline(false),
                TextInput::make('settings.firm')->label(__('Firma nömrəsi'))->numeric()->required($logo)->default(1),
                TextInput::make('settings.period')->label(__('Dövr nömrəsi'))->numeric()->required($logo)->default(1),
                KeyValue::make('settings.warehouse_map')->label(__('Anbar xəritəsi (Logo anbar nr → anbar kodu)'))
                    ->keyLabel(__('Logo anbar nr'))->valueLabel(__('Anbar kodu'))->columnSpanFull(),
            ])->columnSpanFull(),

            Section::make(__('Logo — sorğular (istəyə görə)'))->visible($logo)->collapsible()->collapsed()
                ->description(__('Boş qalsa standart Logo sxemi istifadə olunur. {FIRM}, {PERIOD} və :since dəstəklənir; sütunlar kanonik adlarla (code, name, sku, quantity...) adlandırılmalıdır.'))
                ->schema([
                    Textarea::make('settings.queries.customers')->label(__('Müştərilər'))->rows(6)->placeholder(LogoConnector::defaultQueries()['customers']),
                    Textarea::make('settings.queries.items')->label(__('Məhsullar'))->rows(6)->placeholder(LogoConnector::defaultQueries()['items']),
                    Textarea::make('settings.queries.item_units')->label(__('Alternativ vahidlər'))->rows(5)->placeholder(LogoConnector::defaultQueries()['item_units']),
                    Textarea::make('settings.queries.orders')->label(__('Sifarişlər (hər sətir = sifariş sətri)'))->rows(8)->placeholder(LogoConnector::defaultQueries()['orders']),
                    Textarea::make('settings.writeback_sql')->label(__('Geri yazma sorğusu'))->rows(4)
                        ->placeholder("UPDATE LG_{FIRM}_{PERIOD}_ORFICHE SET GENEXP4 = :status WHERE LOGICALREF = :external_id")
                        ->helperText(__('Parametrlər: :external_id, :number, :status, :delivered_at, :reason_code, :trip_number, :driver_code')),
                ])->columnSpanFull(),

            Section::make(__('1C — OData bağlantısı'))->visible($onec)->columns(2)->schema([
                TextInput::make('settings.base_url')->label(__('OData ünvanı'))->url()->required($onec)
                    ->placeholder('https://1c.company.az/ut11/odata/standard.odata')->columnSpanFull(),
                TextInput::make('settings.username')->label(__('İstifadəçi'))->required($onec),
                TextInput::make('settings.password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')
                    ->required(fn (string $operation, Get $get) => $operation === 'create' && $get('driver') === 'onec_odata')
                    ->dehydrated(fn (?string $state) => filled($state)),
                TextInput::make('settings.orders_days_back')->label(__('İlk sinxronda neçə gün geri'))->numeric()->default(14),
                KeyValue::make('settings.warehouse_map')->label(__('Anbar xəritəsi (Склад Ref_Key → anbar kodu)'))
                    ->keyLabel('Ref_Key')->valueLabel(__('Anbar kodu'))->columnSpanFull(),
                Textarea::make('settings.mapping_json')->label(__('Sahə xəritəsi (JSON, istəyə görə)'))->rows(8)->columnSpanFull()
                    ->placeholder(json_encode(OneCConnector::defaultMapping(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
                    ->helperText(__('Konfiqurasiyanız UT 11-dən fərqlənirsə entity və sahə adlarını burada dəyişin.'))
                    ->rule('nullable')->rule('json'),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->description(fn (ErpConnection $c) => ErpConnection::DRIVERS[$c->driver] ?? $c->driver),
                TextColumn::make('source')->label(__('Mənbə'))->badge()->color('gray'),
                TextColumn::make('interval_minutes')->label(__('İnterval'))->suffix(' dəq'),
                TextColumn::make('last_sync_at')->label(__('Son sinxron'))->since()->placeholder(__('heç vaxt')),
                TextColumn::make('last_status')->label(__('Nəticə'))->badge()
                    ->color(fn (?string $state) => match ($state) { 'ok' => 'success', 'partial' => 'warning', 'error' => 'danger', default => 'gray' })
                    ->tooltip(fn (ErpConnection $c) => $c->last_error),
                IconColumn::make('push_results')->label(__('Geri yazma'))->boolean(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('test')->label(__('Bağlantını yoxla'))->icon(Heroicon::OutlinedSignal)
                        ->visible(fn () => static::canPermission('manage'))
                        ->action(function (ErpConnection $record) {
                            try {
                                $info = app(ErpSyncService::class)->connector($record)->test();
                                Notification::make()->success()->title(__('Bağlantı uğurludur'))->body($info)->send();
                            } catch (Throwable $e) {
                                Notification::make()->danger()->title(__('Bağlantı alınmadı'))->body(mb_substr($e->getMessage(), 0, 300))->send();
                            }
                        }),
                    Action::make('sync')->label(__('İndi sinxronlaşdır'))->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn () => static::canPermission('manage'))
                        ->action(function (ErpConnection $record) {
                            SyncErpConnection::dispatch($record->id, app(CurrentTenant::class)->id());
                            Notification::make()->success()->title(__('Sinxronizasiya növbəyə əlavə edildi'))->body(__('Nəticəni İnteqrasiya jurnalında izləyin.'))->send();
                        }),
                    Action::make('resetCursors')->label(__('Tam yenidən çək'))->icon(Heroicon::OutlinedBackward)->color('warning')
                        ->requiresConfirmation()->modalDescription(__('Növbəti sinxronda bütün məlumat yenidən oxunacaq.'))
                        ->visible(fn () => static::canPermission('manage'))
                        ->action(fn (ErpConnection $record) => $record->forceFill(['cursors' => null])->save()),
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ]);
    }

    /** Keep stored secrets/queries that the form did not resend; decode the 1C mapping JSON. */
    public static function mergeSettings(array $data, ?ErpConnection $existing = null): array
    {
        $settings = array_replace_recursive($existing?->settings ?? [], $data['settings'] ?? []);
        if (isset($settings['mapping_json'])) {
            $settings['mapping'] = filled($settings['mapping_json']) ? json_decode($settings['mapping_json'], true) : null;
        }
        $data['settings'] = $settings;

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListErpConnections::route('/'),
            'create' => CreateErpConnection::route('/create'),
            'edit' => EditErpConnection::route('/{record}/edit'),
        ];
    }
}
