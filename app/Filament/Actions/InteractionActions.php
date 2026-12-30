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
            ->label('Write meeting notes')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Lead|Client $record) => "Notes of a meeting with {$record->businessName()}")
            ->modalSubmitActionLabel('Save')
            ->schema([Grid::make(2)->schema(BusinessFields::interaction())])
            ->action(function (Lead|Client $record, array $data): void {
                $record->recordInteraction(Arr::only($data, ['type', 'happened_at', 'subject', 'description']));

                Notification::make()->title('Meeting notes saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }
}
