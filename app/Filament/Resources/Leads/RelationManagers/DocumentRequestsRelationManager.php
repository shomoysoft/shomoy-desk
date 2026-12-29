<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Models\DocumentRequest;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TagsInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/** Papers asked from the lead, and which ones have arrived. */
#[On('profile-updated')]
class DocumentRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'documentRequests';

    protected static ?string $title = 'Document checklist';

    public function isReadOnly(): bool
    {
        return false;
    }

    /** Number of papers still missing. */
    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->documentRequests()->pending()->count() ?: null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('lead'))
            ->defaultSort('id')
            ->heading('Documents to ask for')
            ->emptyStateHeading('Nothing asked for yet')
            ->emptyStateDescription('Add the papers you need, such as a cash memo or monthly report.')
            ->columns([
                TextColumn::make('name')->label('Document')->weight('bold'),
                TextColumn::make('status')->badge()
                    ->state(fn (DocumentRequest $record) => $record->received_at ? 'Received' : 'Requested')
                    ->color(fn (string $state) => $state === 'Received' ? 'success' : 'warning'),
                TextColumn::make('created_at')->label('Requested')->date('d M Y'),
                TextColumn::make('received_at')->label('Received')->date('d M Y')->placeholder('—'),
            ])
            ->headerActions([
                Action::make('request')
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->label('Ask for documents')
                    ->icon(Heroicon::OutlinedPlus)
                    ->schema([
                        TagsInput::make('names')->label('Documents')->suggestions(DocumentRequest::COMMON)->required()
                            ->nestedRecursiveRules(['string', 'max:255']),
                    ])
                    ->action(fn (array $data) => $this->getOwnerRecord()->requestDocuments($data['names'])),
            ])
            ->recordActions([
                Action::make('markReceived')
                    ->authorize('update')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (DocumentRequest $record) => ! $record->received_at)
                    ->action(function (DocumentRequest $record): void {
                        $record->markReceived();
                        $this->dispatch('profile-updated');
                    }),
                Action::make('markPending')
                    ->authorize('update')
                    ->label('Not received')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (DocumentRequest $record) => (bool) $record->received_at)
                    ->action(fn (DocumentRequest $record) => $record->update(['received_at' => null])),
                DeleteAction::make()->iconButton(),
            ]);
    }
}
