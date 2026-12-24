<?php

namespace App\Filament\Resources\NativeCampaignResource\Pages;

use App\Filament\Resources\NativeCampaignResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListNativeCampaigns extends ListRecords
{
    protected static string $resource = NativeCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
