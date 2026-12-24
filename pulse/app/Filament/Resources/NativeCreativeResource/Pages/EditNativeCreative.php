<?php

namespace App\Filament\Resources\NativeCreativeResource\Pages;

use App\Filament\Resources\NativeCreativeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditNativeCreative extends EditRecord
{
    protected static string $resource = NativeCreativeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
