<?php

namespace App\Filament\App\Resources\Webhooks;

use App\Filament\App\Resources\Webhooks\Pages\CreateWebhookEndpoint;
use App\Filament\App\Resources\Webhooks\Pages\EditWebhookEndpoint;
use App\Filament\App\Resources\Webhooks\Pages\ListWebhookEndpoints;
use App\Filament\App\Resources\Webhooks\RelationManagers\DeliveriesRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Http\OutboundUrlGuard;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

class WebhookEndpointResource extends TenantResource
{
    protected static ?string $model = WebhookEndpoint::class;

    protected static string $permission = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 20;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('Webhook');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Webhook-lar');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                TextInput::make('url')->label('URL')->required()->url()->maxLength(500)
                    ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                        try {
                            OutboundUrlGuard::assertAllowed((string) $value);
                        } catch (\InvalidArgumentException $e) {
                            $fail($e->getMessage());
                        }
                    }),
                TextInput::make('secret')->label(__('İmza sirri (HMAC)'))->password()->revealable()->autocomplete('new-password')
                    ->default(fn () => Str::random(40))->required()->minLength(16)
                    ->helperText(__('Hər sorğu X-QSL-Signature başlığı ilə imzalanır: t=<unix>,v1=hex(hmac_sha256(secret, t + "." + body)).')),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
                CheckboxList::make('events')->label(__('Hadisələr'))->options(WebhookEndpoint::EVENTS)->required()->columns(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->description(fn (WebhookEndpoint $w) => $w->url),
                TextColumn::make('events')->label(__('Hadisələr'))->badge(),
                TextColumn::make('consecutive_failures')->label(__('Ardıcıl xəta'))
                    ->color(fn (int $state) => $state > 0 ? 'danger' : null),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([
                Action::make('test')->label(__('Test göndər'))->icon(Heroicon::OutlinedPaperAirplane)
                    ->visible(fn () => static::canPermission('manage'))
                    ->action(function (WebhookEndpoint $record) {
                        app(WebhookDispatcher::class)->dispatchTo($record, 'ping', ['message' => 'QS Logistics webhook test', 'endpoint' => $record->name]);
                        Notification::make()->success()->title(__('Test hadisəsi növbəyə əlavə edildi'))->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [DeliveriesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhookEndpoints::route('/'),
            'create' => CreateWebhookEndpoint::route('/create'),
            'edit' => EditWebhookEndpoint::route('/{record}/edit'),
        ];
    }
}
