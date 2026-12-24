<?php

namespace App\Filament\Resources\NativeCreativeResource\Pages;

use App\Filament\Resources\NativeCreativeResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListNativeCreatives extends ListRecords
{
    protected static string $resource = NativeCreativeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
