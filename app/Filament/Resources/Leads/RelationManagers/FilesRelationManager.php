<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use Filament\Tables\Table;
use Livewire\Attributes\On;

/** Photos and files from the lead, uploaded several at a time. */
#[On('lead-updated')]
class FilesRelationManager extends DocumentsRelationManager
{
    protected static ?string $title = 'Files';

    public function table(Table $table): Table
    {
        return static::configureTable($table)
            ->headerActions([
                LeadActions::uploadFiles(fn () => $this->getOwnerRecord())
                    ->after(fn () => $this->dispatch('lead-updated')),
            ]);
    }
}
