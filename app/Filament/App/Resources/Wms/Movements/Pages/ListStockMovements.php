<?php

namespace App\Filament\App\Resources\Wms\Movements\Pages;

use App\Filament\App\Resources\Wms\Movements\StockMovementResource;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    protected static string $resource = StockMovementResource::class;
}
