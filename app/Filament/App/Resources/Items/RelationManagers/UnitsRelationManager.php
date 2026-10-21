<?php

namespace App\Filament\App\Resources\Items\RelationManagers;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Unique;

/** Alternative units of an item (box, pallet ...) with their base-unit factor. */
class UnitsRelationManager extends RelationManager
{
    protected static string $relationship = 'units';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Alternativ vahidlər');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('items.view');
    }

    /** Viewing needs items.view, every change needs items.update. */
    public function getAuthorizationResponse(string $action, ?Model $record = null): Response
    {
        $permission = in_array($action, ['viewAny', 'view'], true) ? 'items.view' : 'items.update';

        return Gate::allows($permission) ? Response::allow() : Response::deny();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('unit')->label(__('Vahid'))->required()->maxLength(20)
                ->unique(table: 'item_units', column: 'unit', ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule) => $rule->where('item_id', $this->getOwnerRecord()->getKey())),
            TextInput::make('factor')->label(__('Əsas vahiddə miqdar'))->required()->numeric()->rule('gt:0'),
            TextInput::make('barcode')->label(__('Barkod'))->maxLength(64),
            TextInput::make('weight_kg')->label(__('Çəki (kq)'))->numeric()->minValue(0),
            TextInput::make('volume_m3')->label(__('Həcm (m³)'))->numeric()->minValue(0),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('unit')
            ->columns([
                TextColumn::make('unit')->label(__('Vahid')),
                TextColumn::make('factor')->label(__('Əmsal'))->numeric(3),
                TextColumn::make('barcode')->label(__('Barkod')),
                TextColumn::make('weight_kg')->label(__('Çəki (kq)'))->numeric(3),
                TextColumn::make('volume_m3')->label(__('Həcm (m³)'))->numeric(6),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
