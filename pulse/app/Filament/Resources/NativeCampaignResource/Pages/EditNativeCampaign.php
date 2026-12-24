<?php

namespace App\Filament\Resources\NativeCampaignResource\Pages;

use App\Filament\Resources\NativeCampaignResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditNativeCampaign extends EditRecord
{
    protected static string $resource = NativeCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
