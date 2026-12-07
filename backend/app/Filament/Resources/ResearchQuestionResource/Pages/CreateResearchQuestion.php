<?php

namespace App\Filament\Resources\ResearchQuestionResource\Pages;

use App\Filament\Resources\ResearchQuestionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateResearchQuestion extends CreateRecord
{
    protected static string $resource = ResearchQuestionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['created_by' => auth()->id()];
    }
}
