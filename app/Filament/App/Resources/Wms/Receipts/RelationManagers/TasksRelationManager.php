<?php

namespace App\Filament\App\Resources\Wms\Receipts\RelationManagers;

use App\Filament\App\Resources\Wms\Tasks\WarehouseTaskResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Put-away tasks generated when the receipt was closed. */
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Yerləşdirmə tapşırıqları');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('receipts.view') && $ownerRecord->tasks()->exists();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return WarehouseTaskResource::table($table)->filters([])->toolbarActions([])->paginated(false);
    }
}
