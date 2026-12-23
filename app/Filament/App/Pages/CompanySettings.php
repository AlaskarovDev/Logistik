<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Resources\Vehicles\VehicleResource;
use App\Services\Messaging\CustomerNotifier;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Company profile and operational rules of the current tenant. */
class CompanySettings extends Page
{
    protected string $view = 'filament.app.pages.company-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'İdarəetmə';

    protected static ?int $navigationSort = 5;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Şirkət ayarları');
    }

    public function getTitle(): string
    {
        return __('Şirkət ayarları');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('settings.manage');
    }

    public function mount(): void
    {
        $tenant = app(CurrentTenant::class)->getOrFail();

        $this->form->fill([
            'name' => $tenant->name,
            'legal_name' => $tenant->legal_name,
            'tax_id' => $tenant->tax_id,
            'email' => $tenant->email,
            'phone' => $tenant->phone,
            'timezone' => $tenant->timezone,
            'locale' => $tenant->locale,
            'currency' => $tenant->currency,
            'settings' => array_replace_recursive([
                'security' => ['require_mfa' => false],
                'delivery' => ['geofence_m' => 300, 'geofence_enforced' => true, 'require_signature' => false, 'require_photo' => false],
                'mobile' => ['gps_interval_s' => 30],
                'planning' => ['check_documents' => true, 'check_capacity' => true, 'overload_tolerance_pct' => 0, 'reload_minutes' => 30],
                'messaging' => ['quiet_from' => '21:00', 'quiet_to' => '08:00', 'templates' => CustomerNotifier::defaults()],
                'portal' => ['enabled' => true, 'allow_orders' => true, 'show_prices' => false],
                'wms' => ['over_receipt_tolerance_pct' => 10],
                'fleet' => ['checklist' => [], 'temp_alert_minutes' => 10],
            ], $tenant->settings ?? []),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $tenant = app(CurrentTenant::class)->getOrFail();

        return $schema->statePath('data')->components([
            Section::make(__('Şirkət'))->columns(3)->schema([
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                TextInput::make('legal_name')->label(__('Hüquqi ad'))->maxLength(200),
                TextInput::make('tax_id')->label(__('VÖEN'))->maxLength(32),
                TextInput::make('email')->label(__('E-poçt'))->email(),
                TextInput::make('phone')->label(__('Telefon'))->tel(),
                Select::make('timezone')->label(__('Saat qurşağı'))->required()->searchable()
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list())),
                Select::make('locale')->label(__('Dil'))->required()->options(['az' => 'Azərbaycan', 'ru' => 'Русский', 'en' => 'English']),
                TextInput::make('currency')->label(__('Valyuta'))->required()->length(3),
            ]),
            Section::make(__('Təhlükəsizlik'))->schema([
                Toggle::make('settings.security.require_mfa')->label(__('Bütün istifadəçilər üçün iki faktorlu giriş (2FA) məcburi')),
            ]),
            Section::make(__('Çatdırılma qaydaları'))->columns(2)->visible($tenant->hasModule(Modules::RMS))->schema([
                TextInput::make('settings.delivery.geofence_m')->label(__('Geofence radiusu (m)'))->numeric()->minValue(50)->maxValue(5000)->required(),
                Toggle::make('settings.delivery.geofence_enforced')->label(__('Radiusdan kənarda çatdırılmaya icazə vermə'))->inline(false),
                Toggle::make('settings.delivery.require_signature')->label(__('Müştəri imzası məcburi')),
                Toggle::make('settings.delivery.require_photo')->label(__('Çatdırılma fotosu məcburi')),
                TextInput::make('settings.mobile.gps_interval_s')->label(__('GPS göndərmə intervalı (san)'))->numeric()->minValue(10)->maxValue(600)->required(),
            ]),
            Section::make(__('Planlama qaydaları'))->columns(2)->visible($tenant->hasModule(Modules::RMS))
                ->description(__('Reys yalnız bu yoxlamalardan keçəndə "hazır" edilə bilər.'))
                ->schema([
                    Toggle::make('settings.planning.check_documents')->label(__('Vəsiqə, sığorta və texniki baxış müddətini yoxla')),
                    Toggle::make('settings.planning.check_capacity')->label(__('Maşının tutumunu yoxla')),
                    TextInput::make('settings.planning.overload_tolerance_pct')->label(__('İcazə verilən artıq yük (%)'))->numeric()->minValue(0)->maxValue(50)->required(),
                    TextInput::make('settings.planning.reload_minutes')->label(__('Reyslər arası yenidən yükləmə (dəq)'))->numeric()->minValue(0)->maxValue(240)->required(),
                ]),
            Section::make(__('Yanacaq qiyməti (1 litr / 1 kVt·saat)'))->columns(4)->collapsible()->visible($tenant->hasModule(Modules::RMS))
                ->description(__('Maşının son 90 gündə yanacaq doldurması yoxdursa, reysin xərci bu qiymətlə hesablanır.'))
                ->schema(collect(VehicleResource::FUEL_TYPES)->map(fn (string $label, string $type) => TextInput::make("settings.costs.fuel_prices.{$type}")
                    ->label(__($label))->numeric()->minValue(0)->maxValue(1000))->values()->all()),
            Section::make(__('Müştəri bildirişləri (SMS / WhatsApp)'))->columns(2)->collapsible()->visible($tenant->hasModule(Modules::RMS))
                ->description(__('Göndərmək üçün "Bildiriş kanalları" bölməsində ən azı bir aktiv kanal olmalıdır. İstifadə edə bilərsiniz: :p', ['p' => implode(' ', CustomerNotifier::PLACEHOLDERS)]))
                ->schema([
                    TimePicker::make('settings.messaging.quiet_from')->label(__('Gecə rejimi (başlanğıc)'))->seconds(false)
                        ->helperText(__('Bu saatlarda mesaj getmir, rejim bitəndə göndərilir.')),
                    TimePicker::make('settings.messaging.quiet_to')->label(__('Gecə rejimi (son)'))->seconds(false),
                    ...collect(CustomerNotifier::EVENTS)->flatMap(fn (string $label, string $event) => [
                        Toggle::make("settings.messaging.templates.{$event}.enabled")->label(__($label))->inline(false),
                        Textarea::make("settings.messaging.templates.{$event}.text")->label(__('Mətn'))->rows(2)->maxLength(500),
                    ])->values()->all(),
                ]),
            Section::make(__('Müştəri portalı'))->columns(3)->visible($tenant->hasModule(Modules::RMS))
                ->description(__('Müştəri öz linki ilə sifarişlərini görür. Link müştəri kartında "Müştəri portalı" düyməsi ilə yaradılır.'))
                ->schema([
                    Toggle::make('settings.portal.enabled')->label(__('Portal açıqdır')),
                    Toggle::make('settings.portal.allow_orders')->label(__('Müştəri sifariş verə bilər')),
                    Toggle::make('settings.portal.show_prices')->label(__('Qiymətləri göstər')),
                ]),
            Section::make(__('Anbar (WMS)'))->visible($tenant->hasModule(Modules::WMS))->schema([
                TextInput::make('settings.wms.over_receipt_tolerance_pct')->label(__('Gözləniləndən artıq qəbul toleransı (%)'))->numeric()->minValue(0)->maxValue(100)->required(),
                TextInput::make('settings.wms.gs1_prefix')->label(__('GS1 şirkət prefiksi'))->regex('/^\d{7,10}$/')
                    ->helperText(__('Etiketdəki SSCC nömrəsi üçün. Boşdursa şirkətdaxili nömrə işlənir.')),
            ]),
            Section::make(__('Soyuducu nəzarəti'))->visible($tenant->hasModule(Modules::RMS))->schema([
                TextInput::make('settings.fleet.temp_alert_minutes')->label(__('Temperatur neçə dəqiqə həddən kənar qalsa bildiriş getsin'))->numeric()->integer()->minValue(0)->maxValue(240)->required(),
            ]),
            Section::make(__('Texniki baxış siyahısı (sürücü)'))->visible($tenant->hasModule(Modules::FLEET))
                ->description(__('Boş qalsa standart siyahı istifadə olunur.'))
                ->schema([
                    Repeater::make('settings.fleet.checklist')->hiddenLabel()
                        ->schema([
                            TextInput::make('key')->label(__('Kod'))->required()->alphaDash()->maxLength(40),
                            TextInput::make('label')->label(__('Ad'))->required()->maxLength(120),
                        ])->columns(2)->addActionLabel(__('Bənd əlavə et'))->reorderable(),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(__('Yadda saxla'))->submit('save')->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $tenant = app(CurrentTenant::class)->getOrFail();

        $settings = array_replace_recursive($tenant->settings ?? [], $data['settings'] ?? []);
        // Repeaters replace (not merge) lists.
        if (array_key_exists('checklist', $data['settings']['fleet'] ?? [])) {
            $settings['fleet']['checklist'] = array_values($data['settings']['fleet']['checklist'] ?? []);
        }

        $tenant->fill(Arr::only($data, ['name', 'legal_name', 'tax_id', 'email', 'phone', 'timezone', 'locale', 'currency']));
        $tenant->settings = $settings;
        $tenant->save();

        Notification::make()->success()->title(__('Yadda saxlanıldı'))->send();
    }
}
