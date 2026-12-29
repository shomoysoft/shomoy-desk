<?php

namespace App\Filament\Resources\Shared;

use App\Enums\Priority;
use App\Enums\RequirementStatus;
use App\Filament\Forms\BusinessFields;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Requirement;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * What the lead or client needs, one by one, and who told us.
 *
 * @property Lead|Client $ownerRecord
 */
#[On('profile-updated')]
class RequirementsRelationManager extends RelationManager
{
    protected static string $relationship = 'requirements';

    protected static ?string $title = 'Requirements';

    public function isReadOnly(): bool
    {
        return false;
    }

    /** The summary of the lead links to the requirements. */
    #[On('open-requirement')]
    public function openRequirement(int $requirement): void
    {
        $this->mountAction('edit', context: ['table' => true, 'recordKey' => (string) $requirement]);
    }

    public function form(Schema $schema): Schema
    {
        $requirement = $schema->getRecord();

        return $schema->columns(2)->components(BusinessFields::requirement($this->ownerRecord, $requirement instanceof Requirement ? $requirement : null));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'client', 'contact', 'interaction', 'question']))
            ->defaultSort('id')
            ->emptyStateHeading('No requirements yet')
            ->emptyStateDescription('Write down each thing the client needs, such as "Reports for expenses and profit".')
            ->columns([
                TextColumn::make('title')->weight('bold')->wrap()->searchable()->description(fn (Requirement $record) => $record->description),
                TextColumn::make('category')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('priority')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('contact.name')->label('Told by')->placeholder('—')
                    ->description(fn (Requirement $record) => $record->interaction
                        ? $record->interaction->type->getLabel().', '.$record->interaction->happened_at->format('d M Y')
                        : null),
                // People on the client page may not have access to the lead.
                TextColumn::make('question.text')->label('From question')->wrap()->placeholder('—')
                    ->visible($this->ownerRecord instanceof Lead)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')->wrap()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(RequirementStatus::class),
                SelectFilter::make('priority')->options(Priority::class),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->ownerRecord))
                    ->label('Add requirement')
                    ->icon(Heroicon::OutlinedPlus)
                    ->after(fn () => $this->dispatch('profile-updated')),
            ])
            ->recordActions([
                EditAction::make()->iconButton()->after(fn () => $this->dispatch('profile-updated')),
                DeleteAction::make()->iconButton()->after(fn () => $this->dispatch('profile-updated')),
            ]);
    }
}
