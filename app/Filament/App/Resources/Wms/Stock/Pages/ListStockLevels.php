<?php

namespace App\Filament\App\Resources\Wms\Stock\Pages;

use App\Filament\App\Resources\Wms\Stock\StockLevelResource;
use Filament\Resources\Pages\ListRecords;

class ListStockLevels extends ListRecords
{
    protected static string $resource = StockLevelResource::class;
}
