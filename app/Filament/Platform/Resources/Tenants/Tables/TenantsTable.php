<?php

namespace App\Filament\Platform\Resources\Tenants\Tables;

use App\Support\Modules;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class TenantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Şirkət'))->searchable()->sortable()
                    ->description(fn ($record) => $record->slug),
                TextColumn::make('tax_id')->label(__('VÖEN'))->searchable()->toggleable(),
                TextColumn::make('modules')->label(__('Modullar'))->badge()
                    ->formatStateUsing(fn (string $state) => Modules::labels()[$state] ?? $state),
                TextColumn::make('users_count')->label(__('İstifadəçi'))->counts('users')->sortable(),
                TextColumn::make('license_expires_at')->label(__('Lisenziya'))->date('d.m.Y')->sortable()
                    ->color(fn ($record) => $record->isLicenseValid() ? null : 'danger'),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
                TextColumn::make('created_at')->label(__('Yaradılıb'))->dateTime('d.m.Y H:i')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('Aktiv')),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
