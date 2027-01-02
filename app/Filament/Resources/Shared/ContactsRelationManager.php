<?php

namespace App\Filament\Resources\Shared;

use App\Filament\Forms\BusinessFields;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Support\Country;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * Everyone we talk to at a lead or client.
 *
 * @property Lead|Client $ownerRecord
 */
#[On('profile-updated')]
class ContactsRelationManager extends RelationManager
{
    use SearchesPhoneNumbers;

    protected static string $relationship = 'contacts';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        $contact = $schema->getRecord();

        return $schema->columns(2)->components(BusinessFields::contact($this->ownerRecord, $contact instanceof Contact ? $contact : null));
    }

    public function table(Table $table): Table
    {
        $isPrimary = fn (Contact $record) => $record->id === $this->ownerRecord->primary_contact_id;

        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'client'])->withUsage())
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('is_active')->orderBy('id'))
            ->emptyStateHeading('No contacts yet')
            ->emptyStateDescription('Add the owner first, then the managers you talk to.')
            ->columns([
                TextColumn::make('name')->weight('bold')->searchable()
                    ->description(fn (Contact $record) => implode(' · ', array_filter([
                        $record->designation, $record->role?->getLabel(), $record->is_active ? null : 'Inactive',
                    ])) ?: null)
                    ->icon(fn (Contact $record) => $isPrimary($record) ? Heroicon::Star : null)
                    ->iconColor('warning')
                    ->iconPosition(IconPosition::After)
                    ->tooltip(fn (Contact $record) => $isPrimary($record) ? 'Primary contact' : null),
                TextColumn::make('phone')->searchable()->placeholder('—')->url(fn (?string $state) => $state ? "tel:{$state}" : null)
                    ->description(fn (Contact $record) => $record->whatsapp ? "WhatsApp: {$record->whatsapp}" : null),
                TextColumn::make('email')->searchable()->placeholder('—')->url(fn (?string $state) => $state ? "mailto:{$state}" : null),
                TextColumn::make('country')->formatStateUsing(fn (string $state) => Country::name($state))->placeholder('—')->toggleable(),
                TextColumn::make('preferred_channel')->label('Prefers')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')->wrap()->placeholder('—')->toggleable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->ownerRecord))
                    ->label('Add contact')
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->after(fn (Contact $record, array $data) => $this->saved($record, $data)),
            ])
            ->recordActions([
                Action::make('whatsapp')
                    ->label('Open WhatsApp chat')->tooltip('Open WhatsApp chat')->iconButton()
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->color('gray')
                    ->visible(fn (Contact $record) => (bool) $record->whatsappUrl())
                    ->url(fn (Contact $record) => $record->whatsappUrl(), shouldOpenInNewTab: true),
                EditAction::make()->iconButton()
                    ->mutateRecordDataUsing(fn (Contact $record, array $data) => [...$data, 'is_primary' => $isPrimary($record)])
                    ->after(fn (Contact $record, array $data) => $this->saved($record, $data)),
                ActionGroup::make([
                    Action::make('makePrimary')
                        ->authorize('update')
                        ->icon(Heroicon::OutlinedStar)
                        ->visible(fn (Contact $record) => $record->is_active && ! $isPrimary($record))
                        ->disabled(fn (Contact $record) => ! $this->canBeReached($record))
                        ->tooltip(fn (Contact $record) => $this->canBeReached($record) ? null : 'Add a phone number first')
                        ->action(fn (Contact $record) => $this->saved($record, ['is_primary' => true]))
                        ->successNotificationTitle('Primary contact changed')
                        ->after(fn (Action $action) => $action->success()),
                    Action::make('deactivate')
                        ->authorize('update')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->visible(fn (Contact $record) => $record->is_active)
                        // A contact can be primary on both the lead and the client.
                        ->disabled(fn (Contact $record) => $record->isPrimary())
                        ->tooltip(fn (Contact $record) => $record->isPrimary() ? 'Make another contact the primary one first' : null)
                        ->requiresConfirmation()
                        ->modalDescription('Past interactions stay as they are.')
                        ->action(fn (Contact $record) => $record->update(['is_active' => false])),
                    Action::make('activate')
                        ->authorize('update')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->visible(fn (Contact $record) => ! $record->is_active)
                        ->action(fn (Contact $record) => $record->update(['is_active' => true])),
                    DeleteAction::make(),
                ]),
            ]);
    }

    /** A lead may be reached by WhatsApp or email only. */
    private function canBeReached(Contact $contact): bool
    {
        return filled($contact->phone) || ($this->ownerRecord instanceof Lead && (filled($contact->whatsapp) || filled($contact->email)));
    }

    /** @param  array<string, mixed>  $data */
    private function saved(Contact $contact, array $data): void
    {
        if ($data['is_primary'] ?? false) {
            $this->ownerRecord->setPrimaryContact($contact);
        }

        $this->ownerRecord->refresh();
        $this->dispatch('profile-updated');
    }
}
