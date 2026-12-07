<?php

namespace App\Filament\Resources\ResearchQuestionResource\Pages;

use App\Filament\Resources\ResearchQuestionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListResearchQuestions extends ListRecords
{
    protected static string $resource = ResearchQuestionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
