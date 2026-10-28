<?php

namespace App\Filament\Platform\Resources\Tenants\Schemas;

use App\Support\Modules;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Password;

class TenantForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make(__('Şirkət'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                        TextInput::make('slug')->label(__('Qısa kod (slug)'))
                            ->alphaDash()->maxLength(60)->unique(ignoreRecord: true)
                            ->helperText(__('Boş qalsa avtomatik yaradılır.')),
                        TextInput::make('legal_name')->label(__('Hüquqi ad'))->maxLength(200),
                        TextInput::make('tax_id')->label(__('VÖEN'))->maxLength(32),
                        TextInput::make('email')->label(__('E-poçt'))->email(),
                        TextInput::make('phone')->label(__('Telefon'))->tel(),
                        Select::make('timezone')->label(__('Saat qurşağı'))->required()->default('Asia/Baku')
                            ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable(),
                        Select::make('locale')->label(__('Dil'))->required()->default('az')
                            ->options(['az' => 'Azərbaycan', 'ru' => 'Русский', 'en' => 'English']),
                        TextInput::make('currency')->label(__('Valyuta'))->required()->default('AZN')->length(3),
                    ])->columnSpanFull(),

                Section::make(__('Lisenziya'))
                    ->columns(2)
                    ->schema([
                        CheckboxList::make('modules')->label(__('Aktiv modullar'))
                            ->options(collect(Modules::labels())->except(Modules::CORE)->all())
                            ->columns(2)->columnSpanFull(),
                        TextInput::make('max_users')->label(__('Maks. istifadəçi'))->numeric()->minValue(1),
                        TextInput::make('max_drivers')->label(__('Maks. sürücü'))->numeric()->minValue(1),
                        DatePicker::make('license_expires_at')->label(__('Lisenziya bitmə tarixi')),
                        Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                        Toggle::make('settings.security.require_mfa')->label(__('Bütün istifadəçilər üçün 2FA məcburi')),
                    ])->columnSpanFull(),

                Section::make(__('İlk administrator'))
                    ->description(__('Şirkət yaradılarkən onun administrator hesabı da açılır.'))
                    ->visibleOn('create')
                    ->columns(3)
                    ->schema([
                        TextInput::make('admin.name')->label(__('Ad, soyad'))->required(),
                        TextInput::make('admin.email')->label(__('E-poçt'))->email()->required()
                            ->unique(table: 'users', column: 'email'),
                        TextInput::make('admin.password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')
                            ->required()->rule(Password::defaults()),
                    ])->columnSpanFull(),
            ]);
    }
}
