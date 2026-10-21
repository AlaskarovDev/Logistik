<?php

namespace App\Filament\App\Resources\Imports\Pages;

use App\Filament\App\Resources\Imports\ImportJobResource;
use App\Services\Import\ImportService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListImportJobs extends ListRecords
{
    protected static string $resource = ImportJobResource::class;

    protected function getHeaderActions(): array
    {
        $templates = collect(ImportService::typeLabels())->map(fn ($label, $type) => Action::make("template_{$type}")
            ->label($label)
            ->url(route('imports.template', $type)))->values()->all();

        return [
            ActionGroup::make($templates)->label(__('Şablonu yüklə'))->icon(Heroicon::OutlinedDocumentArrowDown)->button()->color('gray'),
            CreateAction::make()->label(__('Yeni idxal')),
        ];
    }
}
