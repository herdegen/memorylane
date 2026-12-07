<?php

namespace App\Filament\Resources\ResearchQuestionResource\Pages;

use App\Filament\Resources\ResearchQuestionResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditResearchQuestion extends EditRecord
{
    protected static string $resource = ResearchQuestionResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
