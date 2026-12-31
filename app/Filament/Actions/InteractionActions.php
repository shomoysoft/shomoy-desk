<?php

namespace App\Filament\Actions;

use App\Filament\Forms\BusinessFields;
use App\Models\Client;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Livewire\Component;

/** Writing down a meeting that was not scheduled. During a meeting with a lead, the page with the questions is used. */
class InteractionActions
{
    public static function add(): Action
    {
        return Action::make('addInteraction')
            ->authorize('update')
            ->label('Add past meeting')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Lead|Client $record) => "Add a past meeting with {$record->businessName()}")
            ->modalDescription('For a talk that was not scheduled. If it was, use the green tick next to that meeting.')
            ->modalSubmitActionLabel('Save')
            ->schema(fn (Lead|Client $record) => [Grid::make(2)->schema(BusinessFields::interaction($record))])
            ->action(function (Lead|Client $record, array $data): void {
                $record->recordInteraction(Arr::only($data, ['type', 'happened_at', 'subject', 'description']), $data['contact_ids'] ?? []);

                Notification::make()->title('Meeting notes saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    public static function copy(): CopyAction
    {
        return CopyAction::make('copyText')->label('Copy text');
    }
}
