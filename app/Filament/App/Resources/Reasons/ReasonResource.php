<?php

namespace App\Filament\App\Resources\Reasons;

use App\Enums\ReasonKind;
use App\Filament\App\Resources\Reasons\Pages\CreateReason;
use App\Filament\App\Resources\Reasons\Pages\EditReason;
use App\Filament\App\Resources\Reasons\Pages\ListReasons;
use App\Filament\Support\TenantResource;
use App\Models\Reason;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class ReasonResource extends TenantResource
{
    protected static ?string $model = Reason::class;

    protected static string $permission = 'reasons';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static string|UnitEnum|null $navigationGroup = 'Kataloq';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Səbəb kodu');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Səbəb kodları');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(2)
                ->schema([
                    Select::make('kind')->label(__('Növ'))->options(ReasonKind::class)->required()->live(),
                    TextInput::make('code')->label(__('Kod'))->required()->maxLength(30)
                        ->unique(table: 'reasons', column: 'code', ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule, Get $get) => $rule
                                ->where('tenant_id', app(CurrentTenant::class)->id())
                                ->where('kind', $get('kind') instanceof ReasonKind ? $get('kind')->value : $get('kind'))),
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(255)->columnSpan(2),
                    TextInput::make('sort')->label(__('Sıra'))->numeric()->minValue(0)->default(0),
                    Toggle::make('requires_photo')->label(__('Foto tələb olunur')),
                    Toggle::make('requires_note')->label(__('Qeyd tələb olunur')),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('kind')->label(__('Növ'))->badge(),
                TextColumn::make('code')->label(__('Kod'))->searchable(),
                TextColumn::make('name')->label(__('Ad'))->searchable(),
                IconColumn::make('requires_photo')->label(__('Foto'))->boolean(),
                IconColumn::make('requires_note')->label(__('Qeyd'))->boolean(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
                TextColumn::make('sort')->label(__('Sıra'))->sortable(),
            ])
            ->groups([Group::make('kind')->label(__('Növ'))])
            ->defaultGroup('kind')
            ->filters([
                SelectFilter::make('kind')->label(__('Növ'))->options(ReasonKind::class),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReasons::route('/'),
            'create' => CreateReason::route('/create'),
            'edit' => EditReason::route('/{record}/edit'),
        ];
    }
}
