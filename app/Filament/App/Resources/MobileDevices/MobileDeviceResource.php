<?php

namespace App\Filament\App\Resources\MobileDevices;

use App\Filament\App\Resources\MobileDevices\Pages\ListMobileDevices;
use App\Filament\Support\TenantResource;
use App\Models\MobileDevice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class MobileDeviceResource extends TenantResource
{
    protected static ?string $model = MobileDevice::class;

    protected static string $permission = 'users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static string|UnitEnum|null $navigationGroup = 'İdarəetmə';

    protected static ?int $navigationSort = 30;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Mobil cihaz');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Mobil cihazlar');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')->label(__('İstifadəçi'))->searchable()->description(fn (MobileDevice $d) => $d->user?->email),
                TextColumn::make('device_name')->label(__('Cihaz'))->placeholder('—')->description(fn (MobileDevice $d) => $d->platform),
                TextColumn::make('app_version')->label(__('Versiya'))->placeholder('—'),
                TextColumn::make('last_seen_at')->label(__('Son aktivlik'))->since()->sortable()->description(fn (MobileDevice $d) => $d->last_ip),
                IconColumn::make('is_blocked')->label(__('Bloklanıb'))->boolean()->trueColor('danger')->falseColor('gray'),
            ])
            ->recordActions([
                Action::make('toggleBlock')
                    ->label(fn (MobileDevice $d) => $d->is_blocked ? __('Blokdan çıxar') : __('Blokla'))
                    ->icon(fn (MobileDevice $d) => $d->is_blocked ? Heroicon::OutlinedLockOpen : Heroicon::OutlinedLockClosed)
                    ->color(fn (MobileDevice $d) => $d->is_blocked ? 'gray' : 'danger')
                    ->requiresConfirmation()
                    ->visible(fn () => static::canPermission('update'))
                    ->action(function (MobileDevice $d) {
                        $d->forceFill(['is_blocked' => ! $d->is_blocked])->save();
                        if ($d->is_blocked) {
                            $d->user?->tokens()->where('name', $d->device_id)->delete();
                        }
                        activity('security')->performedOn($d)->event($d->is_blocked ? 'device_blocked' : 'device_unblocked')->log('device');
                        Notification::make()->success()->title(__('Yadda saxlanıldı'))->send();
                    }),
            ])
            ->defaultSort('last_seen_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListMobileDevices::route('/')];
    }
}
