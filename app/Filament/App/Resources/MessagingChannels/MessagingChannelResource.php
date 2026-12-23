<?php

namespace App\Filament\App\Resources\MessagingChannels;

use App\Filament\App\Resources\MessagingChannels\Pages\CreateMessagingChannel;
use App\Filament\App\Resources\MessagingChannels\Pages\EditMessagingChannel;
use App\Filament\App\Resources\MessagingChannels\Pages\ListMessagingChannels;
use App\Filament\Support\TenantResource;
use App\Models\MessagingChannel;
use App\Services\Messaging\ChannelSender;
use App\Services\Messaging\CustomerNotifier;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Phone;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
use Throwable;
use UnitEnum;

class MessagingChannelResource extends TenantResource
{
    protected static ?string $model = MessagingChannel::class;

    protected static string $permission = 'messages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 25;

    protected const ABILITY_MAP = [
        'viewAny' => 'manage', 'view' => 'manage',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('Bildiriş kanalı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Bildiriş kanalları');
    }

    public static function form(Schema $schema): Schema
    {
        $http = fn (Get $get) => $get('driver') === 'http';
        $whatsapp = fn (Get $get) => $get('driver') === 'whatsapp_cloud';
        $keep = fn (string $operation) => $operation === 'edit' ? __('Dəyişmək istəmirsinizsə boş saxlayın.') : null;
        $secret = fn (string $driver, string $label) => TextInput::make('settings.secret')->label($label)->password()->revealable()->autocomplete('new-password')
            ->required(fn (string $operation, Get $get) => $operation === 'create' && $get('driver') === $driver)
            ->dehydrated(fn (?string $state) => filled($state))->helperText($keep);

        return $schema->components([
            Section::make()->columns(4)->schema([
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                Select::make('driver')->label(__('Növ'))->options(MessagingChannel::DRIVERS)->required()->live()->disabledOn('edit'),
                TextInput::make('sort')->label(__('Sıra'))->numeric()->minValue(0)->maxValue(1000)->default(10)->required()
                    ->helperText(__('Kiçik nömrə əvvəl yoxlanılır; alınmasa növbəti kanal işləyir.')),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
            ])->columnSpanFull(),

            Section::make(__('SMS provayderi'))->visible($http)->columns(3)
                ->description(__('Provayderin sənədindəki sorğunu yazın. {to}, {text}, {login}, {secret} göndərəndə əvəz olunur.'))
                ->schema([
                    TextInput::make('settings.url')->label(__('Ünvan (URL)'))->required($http)->maxLength(1000)->columnSpan(2)
                        ->placeholder('https://sms.provider.az/api/send')
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                            try {
                                OutboundUrlGuard::assertAllowed(strtr((string) $value, ['{to}' => '0', '{text}' => '0', '{login}' => '0', '{secret}' => '0']));
                            } catch (Throwable $e) {
                                $fail($e->getMessage());
                            }
                        }),
                    Select::make('settings.method')->label(__('Metod'))->options(['POST' => 'POST', 'GET' => 'GET'])->default('POST')->required($http)->live(),
                    TextInput::make('settings.login')->label(__('Login'))->autocomplete('off'),
                    $secret('http', __('Şifrə / API açarı')),
                    Select::make('settings.format')->label(__('Format'))->options(['json' => 'JSON', 'form' => 'Form', 'xml' => 'XML'])->default('json')->required($http)
                        ->visible(fn (Get $get) => $get('settings.method') !== 'GET'),
                    Textarea::make('settings.body')->label(__('Sorğunun mətni'))->rows(6)->columnSpanFull()
                        ->visible(fn (Get $get) => $get('settings.method') !== 'GET')
                        ->placeholder('{"login":"{login}","password":"{secret}","msisdn":"{to}","text":"{text}"}'),
                    KeyValue::make('settings.headers')->label(__('Başlıqlar (istəyə görə)'))->keyLabel(__('Ad'))->valueLabel(__('Dəyər'))->columnSpan(2)
                        ->helperText(__('Məsələn: Authorization → Bearer {secret}')),
                    TextInput::make('settings.success_contains')->label(__('Uğurlu cavabda olan mətn'))->maxLength(120)
                        ->helperText(__('Provayder səhvdə də 200 qaytarırsa doldurun.')),
                    Toggle::make('settings.ascii')->label(__('ə, ş, ğ hərflərini latına çevir (SMS ucuz olur)'))->default(true)->columnSpanFull(),
                ])->columnSpanFull(),

            Section::make(__('WhatsApp Business'))->visible($whatsapp)->columns(3)
                ->description(__('Meta müştəriyə ilk mesajı yalnız təsdiqlənmiş şablonla göndərməyə icazə verir. Hər hadisə üçün şablonun adını yazın.'))
                ->schema([
                    TextInput::make('settings.phone_number_id')->label('Phone number ID')->required($whatsapp)->regex('/^\d+$/'),
                    $secret('whatsapp_cloud', 'Access token'),
                    TextInput::make('settings.api_version')->label(__('API versiyası'))->default('v26.0')->regex('/^v\d+\.\d+$/')->required($whatsapp),
                    ...collect(CustomerNotifier::EVENTS)->map(fn (string $label, string $event) => TextInput::make("settings.templates.{$event}")
                        ->label(__('Şablon: :e', ['e' => __($label)]))->regex('/^[a-z0-9_]+$/')->maxLength(512))->values()->all(),
                    TextInput::make('settings.language')->label(__('Şablonun dili'))->default('az')->regex('/^[a-z]{2,3}(_[A-Z]{2})?$/')->required($whatsapp),
                    TextInput::make('settings.params')->label(__('Şablonun parametrləri (sıra ilə)'))->default('company,orders,eta,link')->columnSpan(2)
                        ->regex('/^\s*(company|customer|orders|eta|driver|link)(\s*,\s*(company|customer|orders|eta|driver|link))*\s*$/')
                        ->helperText('company, customer, orders, eta, driver, link'),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort')->label('#'),
                TextColumn::make('name')->label(__('Ad'))->description(fn (MessagingChannel $c) => MessagingChannel::DRIVERS[$c->driver] ?? $c->driver),
                TextColumn::make('last_used_at')->label(__('Son istifadə'))->since()->placeholder(__('heç vaxt')),
                TextColumn::make('last_status')->label(__('Nəticə'))->badge()->placeholder('—')
                    ->color(fn (?string $state) => $state === 'ok' ? 'success' : 'danger')
                    ->tooltip(fn (MessagingChannel $c) => $c->last_error),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('test')->label(__('Sınaq mesajı'))->icon(Heroicon::OutlinedPaperAirplane)
                        ->visible(fn () => static::canPermission('manage'))
                        ->schema([
                            TextInput::make('phone')->label(__('Telefon'))->tel()->required()->placeholder('050 123 45 67'),
                            Textarea::make('text')->label(__('Mətn'))->required()->maxLength(300)->default('QS Logistics: sınaq mesajı')
                                ->helperText(fn (MessagingChannel $record) => $record->driver === 'whatsapp_cloud'
                                    ? __('WhatsApp sərbəst mətni yalnız son 24 saatda sizə yazmış nömrəyə çatdırır.') : null),
                        ])
                        ->action(function (MessagingChannel $record, array $data) {
                            $phone = Phone::international($data['phone']);
                            if ($phone === null) {
                                Notification::make()->danger()->title(__('Telefon nömrəsi düzgün deyil.'))->send();

                                return;
                            }
                            try {
                                app(ChannelSender::class)->send($record, $phone, $data['text']);
                                $record->forceFill(['last_status' => 'ok', 'last_error' => null, 'last_used_at' => now()])->save();
                                $record->driver === 'test'
                                    ? Notification::make()->success()->title(__('Sınaq kanalı işləyir'))->body(__('Bu kanal heç nə göndərmir.'))->send()
                                    : Notification::make()->success()->title(__('Provayder mesajı qəbul etdi'))->body('+'.$phone)->send();
                            } catch (Throwable $e) {
                                $record->forceFill(['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500), 'last_used_at' => now()])->save();
                                Notification::make()->danger()->title(__('Göndərilmədi'))->body(mb_substr($e->getMessage(), 0, 300))->send();
                            }
                        }),
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->defaultSort('sort');
    }

    /** Keep the stored secret when the form did not resend it; lists are replaced, not merged. */
    public static function mergeSettings(array $data, ?MessagingChannel $existing = null): array
    {
        $data['settings'] = array_replace($existing?->settings ?? [], $data['settings'] ?? []);

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMessagingChannels::route('/'),
            'create' => CreateMessagingChannel::route('/create'),
            'edit' => EditMessagingChannel::route('/{record}/edit'),
        ];
    }
}
