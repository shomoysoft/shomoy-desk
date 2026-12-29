<?php

namespace App\Filament\Resources\Questions\Pages;

use App\Filament\Resources\Questions\QuestionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageQuestions extends ManageRecords
{
    protected static string $resource = QuestionResource::class;

    protected ?string $subheading = 'Questions to pick from on a lead. Changing one here does not change leads that already have it.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New question')];
    }
}
