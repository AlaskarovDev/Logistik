<?php

namespace App\Filament\App\Resources\Wms\Locations\RelationManagers;

use App\Models\Item;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Fixed pick faces of a bin with min/max replenishment levels. */
class PickFacesRelationManager extends RelationManager
{
    protected static string $relationship = 'pickFaces';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Sabit yığım məhsulları (min/max)');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('locations.view');
    }

    public function isReadOnly(): bool
    {
        return ! Gate::allows('locations.update');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('item_id')->label(__('Məhsul'))->required()->searchable()
                ->getSearchResultsUsing(fn (string $search) => Item::query()
                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))
                    ->limit(50)->get()->mapWithKeys(fn ($i) => [$i->id => "{$i->sku} — {$i->name}"]))
                ->getOptionLabelUsing(fn ($value) => ($i = Item::find($value)) ? "{$i->sku} — {$i->name}" : null),
            TextInput::make('min_qty')->label(__('Min'))->numeric()->required()->minValue(0)->default(0),
            TextInput::make('max_qty')->label(__('Maks'))->numeric()->required()->minValue(0)->default(0),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('item.sku')->label('SKU'),
                TextColumn::make('item.name')->label(__('Məhsul')),
                TextColumn::make('min_qty')->label(__('Min')),
                TextColumn::make('max_qty')->label(__('Maks')),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
