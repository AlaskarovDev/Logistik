<?php

namespace App\Filament\App\Resources\Trips\RelationManagers;

use App\Enums\TripStatus;
use App\Models\TripExpense;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ExpensesRelationManager extends RelationManager
{
    protected static string $relationship = 'expenses';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Əlavə xərclər');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('costs.view');
    }

    /** Expenses often arrive after the trip is closed, so only cancelled trips are locked. */
    public function isReadOnly(): bool
    {
        return ! Gate::allows('costs.manage') || $this->getOwnerRecord()->status === TripStatus::Cancelled;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('type')->label(__('Növ'))->options(TripExpense::TYPES)->required(),
            TextInput::make('amount')->label(__('Məbləğ'))->numeric()->required()->gt(0)->maxValue(9999999),
            TextInput::make('note')->label(__('Qeyd'))->maxLength(255)->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        $manage = fn () => ! $this->isReadOnly();

        return $table
            ->modelLabel(__('xərc'))
            ->modifyQueryUsing(fn ($query) => $query->with('creator'))
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i'),
                TextColumn::make('type')->label(__('Növ'))->badge()->color('gray')->formatStateUsing(fn (string $state) => __(TripExpense::TYPES[$state] ?? $state)),
                TextColumn::make('note')->label(__('Qeyd'))->placeholder('—')->wrap(),
                TextColumn::make('creator.name')->label(__('İstifadəçi'))->placeholder('—'),
                TextColumn::make('amount')->label(__('Məbləğ'))->numeric(2)->alignEnd()->summarize(Sum::make()->label(__('Cəmi'))->numeric(2)),
            ])
            ->headerActions([
                CreateAction::make()->authorize($manage)->mutateDataUsing(fn (array $data) => $data + ['created_by' => auth()->id()])
                    ->after(fn () => $this->dispatch('trip-expenses-changed')),
            ])
            ->recordActions([
                EditAction::make()->authorize($manage)->after(fn () => $this->dispatch('trip-expenses-changed')),
                DeleteAction::make()->authorize($manage)->after(fn () => $this->dispatch('trip-expenses-changed')),
            ])
            ->paginated(false);
    }
}
