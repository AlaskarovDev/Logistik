<?php

namespace App\Filament\App\Resources\CustomerMessages\Pages;

use App\Filament\App\Resources\CustomerMessages\CustomerMessageResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomerMessages extends ListRecords
{
    protected static string $resource = CustomerMessageResource::class;
}
