<?php

namespace App\Filament\Actions;

use App\Models\User;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Gives the selected leads or clients to one person. */
class AssignAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('assign')
            ->authorize(fn () => auth()->user()->isAdmin())
            ->label('Assign to')
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalSubmitActionLabel('Assign')
            ->schema([
                Select::make('assigned_to')->label('Person')->required()->searchable()
                    ->options(fn () => User::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            ])
            ->action(function (Collection $records, array $data): void {
                $records->each(fn (Model $record) => $record->update(['assigned_to' => $data['assigned_to']]));

                Notification::make()->title($records->count().' assigned')->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }
}
