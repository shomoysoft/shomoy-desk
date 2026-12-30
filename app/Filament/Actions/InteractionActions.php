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

/** Writing down a call, chat or meeting that already took place. During a call with a lead, the call page is used. */
class InteractionActions
{
    public static function add(): Action
    {
        return Action::make('addInteraction')
            ->authorize('update')
            ->label('Add call or meeting')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Lead|Client $record) => "Call or meeting with {$record->businessName()}")
            ->modalSubmitActionLabel('Save')
            ->schema([Grid::make(2)->schema(BusinessFields::interaction())])
            ->action(function (Lead|Client $record, array $data): void {
                $record->recordInteraction(Arr::only($data, ['type', 'happened_at', 'subject', 'description']));

                Notification::make()->title('Saved in the history')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }
}
