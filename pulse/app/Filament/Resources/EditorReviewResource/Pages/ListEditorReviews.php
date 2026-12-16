<?php

namespace App\Filament\Resources\EditorReviewResource\Pages;

use App\Filament\Resources\EditorReviewResource;
use App\Filament\Resources\EditorReviewResource\Widgets\EditorMonitorStats;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListEditorReviews extends ListRecords
{
    protected static string $resource = EditorReviewResource::class;

    protected function getHeaderWidgets(): array
    {
        return [EditorMonitorStats::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settings')->label('OpenAI Editor settings')->icon('heroicon-o-cog-6-tooth')->color('gray')
                ->url(fn () => \App\Filament\Pages\ManageOpenAiEditor::getUrl()),
        ];
    }
}
