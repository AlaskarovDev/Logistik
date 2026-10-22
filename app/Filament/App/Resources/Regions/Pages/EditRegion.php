<?php

namespace App\Filament\App\Resources\Regions\Pages;

use App\Filament\App\Resources\Regions\RegionResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditRegion extends EditRecord
{
    protected static string $resource = RegionResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $users = $this->record->users()->get();
        $data['user_ids'] = $users->pluck('id')->all();
        $data['default_user_ids'] = $users->filter(fn ($u) => $u->pivot->is_default)->pluck('id')->all();

        return $data;
    }

    protected function afterSave(): void
    {
        RegionResource::syncUsers($this->record, $this->form->getRawState());
    }
}
