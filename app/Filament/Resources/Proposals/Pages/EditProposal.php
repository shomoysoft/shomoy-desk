<?php

namespace App\Filament\Resources\Proposals\Pages;

use App\Filament\Actions\PdfActions;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Proposals\ProposalResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditProposal extends EditRecord
{
    protected static string $resource = ProposalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('project')
                ->authorize(fn () => ProjectResource::canAccess())
                ->label('Open project')
                ->icon(Heroicon::OutlinedBriefcase)
                ->color('gray')
                ->url(fn () => ProjectResource::getUrl('view', ['record' => $this->getRecord()->project_id])),
            PdfActions::proposal()->label('Generate PDF'),
            DeleteAction::make(),
        ];
    }
}
