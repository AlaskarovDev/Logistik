<?php

namespace App\Filament\App\Resources\TrackerConnections;

use App\Filament\App\Resources\TrackerConnections\Pages\CreateTrackerConnection;
use App\Filament\App\Resources\TrackerConnections\Pages\EditTrackerConnection;
use App\Filament\App\Resources\TrackerConnections\Pages\ListTrackerConnections;
use App\Filament\Support\TenantResource;
use App\Integrations\Telematics\TrackerSyncService;
use App\Integrations\Telematics\WialonClient;
use App\Models\TrackerConnection;
use App\Support\Http\OutboundUrlGuard;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;
use UnitEnum;

class TrackerConnectionResource extends TenantResource
{
    protected static ?string $model = TrackerConnection::class;

    protected static string $permission = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 7;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('GPS bağlantısı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('GPS bağlantıları');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)
                ->description(__('Maşınlar GPS platformasından avtomatik oxunur. Maşın kartında "GPS tracker ID" xanasına cihazın IMEI-ni, Wialon ID-ni və ya obyektin adını yazın; boşdursa obyektin adı dövlət nömrəsi ilə tutuşdurulur. Platforması olmayan cihazlar üçün API-yə göndərmə (Traccar) də işləyir.'))
                ->schema([
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(120)->default('Wialon'),
                    Select::make('driver')->label(__('Platforma'))->options(TrackerConnection::DRIVERS)->default('wialon')->required()->disabledOn('edit'),
                    TextInput::make('interval_minutes')->label(__('İnterval (dəq)'))->numeric()->integer()->minValue(1)->maxValue(60)->default(2)->required(),
                    TextInput::make('settings.base_url')->label(__('Server ünvanı'))->url()->required()->default(WialonClient::DEFAULT_URL)
                        ->helperText(__('Wialon Local üçün öz serverinizin ünvanı.'))
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                            try {
                                OutboundUrlGuard::assertAllowed((string) $value);
                            } catch (Throwable $e) {
                                $fail($e->getMessage());
                            }
                        }),
                    TextInput::make('settings.secret')->label('Token')->password()->revealable()->autocomplete('new-password')
                        ->required(fn (string $operation) => $operation === 'create')
                        ->dehydrated(fn (?string $state) => filled($state))
                        ->helperText(fn (string $operation) => $operation === 'edit' ? __('Dəyişmək istəmirsinizsə boş saxlayın.') : __('Yalnız "Online tracking" icazəsi kifayətdir.')),
                    TextInput::make('settings.temp_sensor')->label(__('Temperatur sensorunun adı'))->maxLength(100)
                        ->helperText(__('Boşdursa "temperature" növlü ilk sensor götürülür.')),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->description(fn (TrackerConnection $c) => TrackerConnection::DRIVERS[$c->driver] ?? $c->driver),
                TextColumn::make('interval_minutes')->label(__('İnterval'))->suffix(' dəq'),
                TextColumn::make('last_sync_at')->label(__('Son sinxron'))->since()->placeholder(__('heç vaxt')),
                TextColumn::make('last_status')->label(__('Nəticə'))->badge()->placeholder('—')
                    ->color(fn (?string $state) => match ($state) { 'ok' => 'success', 'partial' => 'warning', 'error' => 'danger', default => 'gray' })
                    ->description(fn (TrackerConnection $c) => $c->last_error ? mb_substr($c->last_error, 0, 160) : null)->wrap(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([
                Action::make('sync')->label(__('Yoxla və oxu'))->icon(Heroicon::OutlinedSignal)
                    ->visible(fn () => static::canPermission('manage'))
                    ->action(function (TrackerConnection $record) {
                        try {
                            $r = app(TrackerSyncService::class)->sync($record);
                            Notification::make()->{$r['unknown'] === [] ? 'success' : 'warning'}()
                                ->title(__(':u obyekt oxundu, :s yeni mövqe', ['u' => $r['units'], 's' => $r['stored']]))
                                ->body($r['unknown'] === [] ? null : __('Maşın kartında tapılmadı: :u', ['u' => implode(', ', array_slice($r['unknown'], 0, 15))]))->send();
                        } catch (Throwable $e) {
                            Notification::make()->danger()->title(__('Bağlantı alınmadı'))->body(mb_substr($e->getMessage(), 0, 300))->send();
                        }
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function mergeSettings(array $data, ?TrackerConnection $existing = null): array
    {
        $data['settings'] = array_replace($existing?->settings ?? [], $data['settings'] ?? []);

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrackerConnections::route('/'),
            'create' => CreateTrackerConnection::route('/create'),
            'edit' => EditTrackerConnection::route('/{record}/edit'),
        ];
    }
}
