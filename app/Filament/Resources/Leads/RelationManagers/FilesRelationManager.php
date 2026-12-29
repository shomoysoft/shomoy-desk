<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Enums\DocumentCategory;
use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Livewire\Attributes\On;

/** Photos and files from the lead, uploaded several at a time. */
#[On('profile-updated')]
class FilesRelationManager extends DocumentsRelationManager
{
    protected static ?string $title = 'Documents';

    /** Details only: to change the file itself, delete it and upload again. */
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Name')->required()->maxLength(255),
            Select::make('category')->options(DocumentCategory::forLeads())->required()->native(false),
            Textarea::make('description')->rows(2)->maxLength(1000)->columnSpanFull(),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return static::configureTable($table)
            ->emptyStateHeading('No documents yet')
            ->emptyStateDescription('Upload cash memos, reports, diary pages or screenshots.')
            ->filters([
                SelectFilter::make('category')->options(DocumentCategory::forLeads()),
            ])
            ->headerActions([
                LeadActions::uploadFiles()
                    ->record(fn () => $this->getOwnerRecord())
                    ->after(fn () => $this->dispatch('profile-updated')),
            ]);
    }
}
