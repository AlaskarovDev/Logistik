<?php

namespace App\Filament\App\Resources\VehicleModels;

use App\Filament\App\Resources\VehicleModels\Pages\CreateVehicleModel;
use App\Filament\App\Resources\VehicleModels\Pages\EditVehicleModel;
use App\Filament\App\Resources\VehicleModels\Pages\ListVehicleModels;
use App\Filament\Support\TenantResource;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use App\Support\Rms\LoadPlan;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * Vehicle models: which built-in side image a brand + model uses on the load plan,
 * or the company's own photo, uploaded by hand (no internet search: image rights
 * stay with the company), on which the cargo space and axles are marked once.
 */
class VehicleModelResource extends TenantResource
{
    protected static ?string $model = VehicleModel::class;

    protected static string $permission = 'vehicles';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 41;

    protected static ?string $recordTitleAttribute = 'model';

    public static function getModelLabel(): string
    {
        return __('Maşın modeli');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Maşın modelləri');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Model'))->columns(2)->schema([
                TextInput::make('brand')->label(__('Marka'))->required()->maxLength(60)
                    ->default(fn () => mb_substr((string) request()->query('brand', ''), 0, 60) ?: null)
                    ->datalist(fn () => Vehicle::query()->whereNotNull('brand')->distinct()->orderBy('brand')->limit(200)->pluck('brand')->all()),
                TextInput::make('model')->label(__('Model'))->required()->maxLength(60)
                    ->default(fn () => mb_substr((string) request()->query('model', ''), 0, 60) ?: null)
                    ->datalist(fn () => Vehicle::query()->whereNotNull('model')->distinct()->orderBy('model')->limit(200)->pluck('model')->all())
                    ->unique(table: 'vehicle_models', column: 'model', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, callable $get) => $rule->where('tenant_id', app(CurrentTenant::class)->id())->where('brand', $get('brand'))),
                Radio::make('kind')->label(__('Hazır şəkil'))->required()->default('rigid')
                    ->options(LoadPlan::kindLabels())
                    ->descriptions(collect(LoadPlan::ART)->map(fn (array $a, string $k) => new HtmlString(
                        '<img src="'.e(asset($a['image'])).'" alt="" style="height:46px;margin-top:4px">'))->all())
                    ->columns(3)
                    ->helperText(__('Yükləmə planında bu modelin maşınları bu şəkillə göstərilir. Aşağıda öz fotonuzu da yükləyə bilərsiniz.'))
                    ->columnSpanFull(),
                FileUpload::make('photo_path')->label(__('Öz fotonuz (istəyə görə, yandan görünüş)'))->image()
                    ->disk('local')->visibility('private')
                    ->directory(fn () => 'vehicle-models/'.app(CurrentTenant::class)->id())
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(8 * 1024)
                    ->helperText(__('Maşının düz yandan çəkilmiş şəkli (kabin solda). Fonu ağ və ya şəffaf olan şəkil ən yaxşı nəticə verir.'))
                    ->columnSpanFull(),
            ])->columnSpanFull(),
            Section::make(__('Kuzov və oxlar'))
                ->description(__('Şəkil üzərində kuzovun yük yerini siçanla çəkin, sonra təkərlərin (oxların) mərkəzinə klikləyin. Paletlər yükləmə planında bu yerə düzülür.'))
                ->visible(fn (?Model $record) => filled($record?->photo_path))
                ->collapsible()
                ->schema([
                    ViewField::make('marking')->hiddenLabel()->view('filament.forms.vehicle-photo-marker')
                        ->viewData(fn (?Model $record) => ['photo' => $record?->photoUrl()]),
                ])->columnSpanFull(),
            Section::make()->visible(fn (?Model $record) => blank($record?->photo_path))->schema([
                TextEntry::make('marking_hint')->hiddenLabel()
                    ->state(__('Öz fotonuzu yükləyib yadda saxlasanız, burada kuzovu və oxları işarələyəcəksiniz. Foto olmasa, seçilmiş hazır şəkil işlədilir.')),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('photo_path')->label(__('Şəkil'))
                    ->getStateUsing(fn (VehicleModel $record) => ($record->isMarked() ? $record->photoUrl() : null)
                        ?? asset(LoadPlan::ART[$record->kind]['image'] ?? LoadPlan::ART['rigid']['image']))->imageHeight(40),
                TextColumn::make('kind')->label(__('Növ'))->badge()->color('gray')
                    ->formatStateUsing(fn (?string $state) => LoadPlan::kindLabels()[$state] ?? $state),
                TextColumn::make('brand')->label(__('Marka'))->searchable()->sortable(),
                TextColumn::make('model')->label(__('Model'))->searchable()->sortable(),
                IconColumn::make('marked')->label(__('Öz foto'))->boolean()
                    ->getStateUsing(fn (VehicleModel $record) => $record->isMarked()),
                TextColumn::make('vehicles')->label(__('Maşın sayı'))->alignEnd()
                    ->getStateUsing(fn (VehicleModel $record) => Vehicle::query()
                        ->whereRaw('lower(brand) = ?', [mb_strtolower($record->brand)])
                        ->whereRaw('lower(model) = ?', [mb_strtolower($record->model)])->count()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('brand');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVehicleModels::route('/'),
            'create' => CreateVehicleModel::route('/create'),
            'edit' => EditVehicleModel::route('/{record}/edit'),
        ];
    }
}
