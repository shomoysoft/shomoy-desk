<?php

namespace App\Filament\Resources\Questions\Pages;

use App\Filament\Resources\Questions\QuestionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageQuestions extends ManageRecords
{
    protected static string $resource = QuestionResource::class;

    protected ?string $subheading = 'These questions are open during every call. Changing one here does not change answers that were already given.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New question')];
    }
}
