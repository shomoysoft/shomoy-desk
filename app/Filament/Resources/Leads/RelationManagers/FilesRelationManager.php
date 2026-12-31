<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/** Documents of a lead, collected or prepared by us. */
#[On('profile-updated')]
class FilesRelationManager extends DocumentsRelationManager
{
    protected static ?string $title = 'Client documents';

    /** Access to a lead includes its documents, also without access to the documents section. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()->can('view', $ownerRecord);
    }

    /** Details only: to change the file itself, delete it and upload again. */
    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('title')->required()->maxLength(255),
            Textarea::make('description')->label('Note (optional)')->rows(2)->maxLength(1000),
        ]);
    }

    public function table(Table $table): Table
    {
        static::configureTable($table)
            ->emptyStateHeading('No documents yet')
            ->emptyStateDescription('Upload documents you collected from the client or prepared for them.')
            ->filters([])
            ->headerActions([
                LeadActions::uploadFiles()
                    ->record(fn () => $this->getOwnerRecord())
                    ->after(fn () => $this->dispatch('profile-updated')),
            ]);

        $table->getColumn('category')->hidden();
        $table->getColumn('description')->label('Note');
        $table->getColumn('created_at')->label('Uploaded')->date('d M Y');

        return $table;
    }
}
