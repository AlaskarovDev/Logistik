<?php

namespace App\Filament\App\Resources\ApiClients;

use App\Filament\App\Resources\ApiClients\Pages\CreateApiClient;
use App\Filament\App\Resources\ApiClients\Pages\EditApiClient;
use App\Filament\App\Resources\ApiClients\Pages\ListApiClients;
use App\Filament\Support\TenantResource;
use App\Models\ApiClient;
use App\Models\FinaxConnection;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Symfony\Component\HttpFoundation\IpUtils;
use UnitEnum;

class ApiClientResource extends TenantResource
{
    protected static ?string $model = ApiClient::class;

    protected static string $permission = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 10;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('API açarı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('API açarları');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120)
                    ->helperText(__('Məs: "Logo Tiger — mərkəzi ofis" və ya "1C konnektor"')),
                TextInput::make('default_source')->label(__('Mənbə kodu (source)'))->required()->default('erp')
                    ->regex('/^[a-z0-9_\-]{1,40}$/')
                    ->helperText(__('Bu açarla gələn qeydlər bu mənbə ilə işarələnir: logo, 1c, erp ...')),
                CheckboxList::make('scopes')->label(__('İcazələr'))->options(ApiClient::SCOPES)->required()->columns(2)->columnSpanFull(),
                TagsInput::make('ip_allowlist')->label(__('İcazəli IP / şəbəkələr'))
                    ->placeholder('203.0.113.10, 10.0.0.0/24')
                    ->helperText(__('Boş qalsa istənilən IP-dən istifadə oluna bilər.'))
                    ->nestedRecursiveRules([fn () => function (string $attr, $value, \Closure $fail) {
                        if (! filter_var(explode('/', (string) $value)[0], FILTER_VALIDATE_IP)) {
                            $fail(__('Yanlış IP: :v', ['v' => $value]));
                        }
                    }]),
                DatePicker::make('expires_at')->label(__('Bitmə tarixi')),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->searchable()
                    ->description(fn (ApiClient $c) => 'qsl_'.$c->key_prefix.'_••••'),
                TextColumn::make('default_source')->label(__('Mənbə'))->badge()->color('gray'),
                TextColumn::make('scopes')->label(__('İcazələr'))->badge(),
                TextColumn::make('last_used_at')->label(__('Son istifadə'))->since()->placeholder(__('heç vaxt'))
                    ->description(fn (ApiClient $c) => $c->last_used_ip),
                TextColumn::make('expires_at')->label(__('Bitir'))->date('d.m.Y')->placeholder('—'),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('rotate')->label(__('Açarı yenilə'))->icon(Heroicon::OutlinedArrowPath)->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(__('Köhnə açar dərhal işləməyəcək. ERP-də yeni açarı yazmağı unutmayın.'))
                    ->visible(fn (ApiClient $record) => static::canRotate($record))
                    ->action(function (ApiClient $record) {
                        $key = $record->issueKey();
                        $record->save();
                        activity('security')->performedOn($record)->event('api_key_rotated')->log('api_key_rotated');
                        static::showKeyOnce($key);
                    }),
                DeleteAction::make(),
            ]);
    }

    /** The Finax key can change administrators; it is replaced only by pairing again. */
    public static function canRotate(ApiClient $client): bool
    {
        return static::canPermission('manage') && ! FinaxConnection::query()->where('api_client_id', $client->id)->exists();
    }

    public static function showKeyOnce(string $key): void
    {
        Notification::make()
            ->title(__('API açarı — yalnız indi göstərilir'))
            ->body(__('Açarı təhlükəsiz yerdə saxlayın, sonra yenidən göstərilməyəcək:')."\n\n**{$key}**")
            ->warning()
            ->persistent()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListApiClients::route('/'),
            'create' => CreateApiClient::route('/create'),
            'edit' => EditApiClient::route('/{record}/edit'),
        ];
    }
}
