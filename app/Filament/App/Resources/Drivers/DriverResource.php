<?php

namespace App\Filament\App\Resources\Drivers;

use App\Filament\App\Resources\Drivers\Pages\CreateDriver;
use App\Filament\App\Resources\Drivers\Pages\EditDriver;
use App\Filament\App\Resources\Drivers\Pages\ListDrivers;
use App\Filament\Support\TenantResource;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\DriverAccountService;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;
use OverflowException;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class DriverResource extends TenantResource
{
    protected static ?string $model = Driver::class;

    protected static string $permission = 'drivers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Sürücü');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Sürücülər');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class)
            ->with(['warehouse', 'defaultVehicle', 'user']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Əsas'))->columns(3)->schema([
                TextInput::make('code')->label(__('Kod'))->required()->maxLength(50)
                    ->unique(table: 'drivers', column: 'code', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                TextInput::make('name')->label(__('Ad, soyad'))->required()->maxLength(255),
                TextInput::make('phone')->label(__('Telefon'))->tel()->maxLength(32),
                TextInput::make('license_no')->label(__('Sürücülük vəsiqəsi №'))->maxLength(40),
                TextInput::make('license_categories')->label(__('Kateqoriyalar'))->maxLength(20)->placeholder('B, C'),
                DatePicker::make('license_expires_at')->label(__('Vəsiqə bitir')),
                Select::make('region_id')->label(__('Region'))->relationship('region', 'name')->preload(),
                Select::make('warehouse_id')->label(__('Baza anbarı'))
                    ->options(fn () => Warehouse::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                Select::make('default_vehicle_id')->label(__('Əsas maşın'))
                    ->options(fn () => Vehicle::query()->where('is_active', true)->orderBy('plate')->pluck('plate', 'id'))
                    ->searchable(),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
            ])->columnSpanFull(),
            Section::make(__('İş qaydası'))->columns(3)->schema([
                TimePicker::make('shift_start')->label(__('Növbə başlayır'))->seconds(false)->default('08:00')->required(),
                TimePicker::make('shift_end')->label(__('Növbə bitir'))->seconds(false)->default('19:00')->required()->after('shift_start'),
                TextInput::make('break_minutes')->label(__('Fasilə (dəq)'))->numeric()->integer()->minValue(0)->maxValue(180)
                    ->helperText(__('Boşdursa fasilə planlanmır')),
                TimePicker::make('break_from')->label(__('Fasilə ən tez'))->seconds(false)->requiredWith('break_minutes'),
                TimePicker::make('break_to')->label(__('Fasilə ən gec bitir'))->seconds(false)->after('break_from'),
            ])->columnSpanFull(),
            Section::make(__('Reys üzrə haqq'))->columns(3)
                ->description(__('Reysin xərcinə əlavə olunur. Sabit maaşlı sürücü üçün boş saxlayın və ya orta günlük dəyəri "1 reys" xanasına yazın.'))
                ->visible(fn () => Gate::allows('costs.view'))->disabled(fn () => ! Gate::allows('costs.manage'))->schema([
                    TextInput::make('pay_per_trip')->label(__('1 reys'))->numeric()->minValue(0),
                    TextInput::make('pay_per_stop')->label(__('1 çatdırılmış dayanacaq'))->numeric()->minValue(0),
                    TextInput::make('pay_per_km')->label(__('1 km'))->numeric()->minValue(0),
                ])->columnSpanFull(),
            Section::make(__('Mobil tətbiq nəzarətləri'))
                ->description(__('Sürücü tətbiqində hansı yoxlamaların aktiv olduğunu idarə edin.'))
                ->columns(3)->schema([
                    Toggle::make('require_inspection')->label(__('Texniki baxış (DVIR)'))->default(true)->inline(false)
                        ->helperText(__('Yalnız günün ilk çıxışında və son qayıdışında soruşulur.')),
                    Toggle::make('track_location')->label(__('GPS izləmə'))->default(true)->inline(false)
                        ->helperText(__('Söndürülsə reys zamanı mövqe göndərilmir (canlı izləmə və müştəri xəritəsi işləməz).')),
                    Toggle::make('allow_remote_delivery')->label(__('Geofence yoxlamasını keç'))->inline(false)
                        ->helperText(__('Aktivdirsə sürücü müştəri ünvanından uzaqda da "Çatdım / Çatdırıldı" edə bilər.')),
                    Toggle::make('enforce_sequence')->label(__('Dayanacaqları yalnız ardıcıllıqla'))->inline(false),
                    Toggle::make('can_collect_cash')->label(__('Ödəniş toplaya bilər (COD)'))->default(true)->inline(false),
                ])->columnSpanFull(),
            Section::make(__('Mobil tətbiq girişi'))->columns(2)->schema([
                TextEntry::make('user.email')->label(__('Hesab'))
                    ->visible(fn (?Driver $record) => $record?->user_id !== null),
                TextEntry::make('no_account')->hiddenLabel()
                    ->state(__('Mobil hesab yoxdur. Siyahıdakı "Mobil hesab yarat" əməliyyatından istifadə edin.'))
                    ->visible(fn (?Driver $record, string $operation) => $operation === 'edit' && $record?->user_id === null),
                TextInput::make('account_email')->label(__('E-poçt (login)'))->email()->maxLength(190)->autocomplete('off')
                    ->unique(table: 'users', column: 'email')
                    ->requiredWith('account_password')
                    ->visibleOn('create'),
                TextInput::make('account_password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')
                    ->rule(Password::defaults())
                    ->requiredWith('account_email')
                    ->visibleOn('create'),
            ])->columnSpanFull(),
            Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('Kod'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable()
                    ->description(fn (Driver $d) => $d->phone),
                TextColumn::make('warehouse.name')->label(__('Anbar'))->toggleable(),
                TextColumn::make('defaultVehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextColumn::make('last_seen_at')->label(__('Son görünmə'))->since()->sortable()->placeholder('—')
                    ->color(fn (Driver $d) => $d->isOnline() ? 'success' : 'gray'),
                IconColumn::make('user_id')->label(__('Mobil hesab'))->boolean()
                    ->getStateUsing(fn (Driver $d) => $d->user_id !== null)
                    ->tooltip(fn (Driver $d) => $d->user?->email),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('warehouse_id')->label(__('Anbar'))
                    ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    Action::make('createAccount')->label(__('Mobil hesab yarat'))
                        ->icon(Heroicon::OutlinedDevicePhoneMobile)
                        ->visible(fn (Driver $record) => $record->user_id === null && ! $record->trashed() && static::canPermission('update'))
                        ->schema([
                            TextInput::make('email')->label(__('E-poçt (login)'))->email()->required()->maxLength(190)->autocomplete('off')
                                ->unique(table: 'users', column: 'email'),
                            TextInput::make('password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')->required()
                                ->rule(Password::defaults()),
                        ])
                        ->action(function (Driver $record, array $data) {
                            static::guardLimits(fn () => app(DriverAccountService::class)->attachAccount($record, $data['email'], $data['password']));
                            Notification::make()->success()->title(__('Mobil hesab yaradıldı'))->send();
                        }),
                    Action::make('resetPassword')->label(__('Şifrəni sıfırla'))
                        ->icon(Heroicon::OutlinedKey)->color('warning')
                        ->visible(fn (Driver $record) => $record->user_id !== null && static::canPermission('update'))
                        ->modalDescription(__('Sürücü mobil tətbiqdən çıxarılacaq və yeni şifrə ilə daxil olmalı olacaq.'))
                        ->schema([
                            TextInput::make('password')->label(__('Yeni şifrə'))->password()->revealable()->autocomplete('new-password')->required()
                                ->rule(Password::defaults()),
                        ])
                        ->action(function (Driver $record, array $data) {
                            app(DriverAccountService::class)->resetPassword($record, $data['password']);
                            Notification::make()->success()->title(__('Şifrə yeniləndi, aktiv sessiyalar bağlandı'))->send();
                        }),
                    DeleteAction::make()
                        ->after(fn (Driver $record) => app(DriverAccountService::class)->deactivateAccount($record)),
                    RestoreAction::make(),
                    ForceDeleteAction::make()
                        ->before(fn (Driver $record) => app(DriverAccountService::class)->deactivateAccount($record)),
                ]),
            ])
            ->defaultSort('name');
    }

    /** Turn a licence-limit breach into a notification and stop the action. */
    public static function guardLimits(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (OverflowException $e) {
            Notification::make()->danger()->title(__('Lisenziya limiti'))->body($e->getMessage())->send();

            throw new Halt;
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDrivers::route('/'),
            'create' => CreateDriver::route('/create'),
            'edit' => EditDriver::route('/{record}/edit'),
        ];
    }
}
