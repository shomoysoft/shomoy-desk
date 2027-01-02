<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Shared\BusinessProfile;
use App\Filament\Resources\Shared\SearchesPhoneNumbers;
use App\Models\Client;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ListClients extends ListRecords
{
    use SearchesPhoneNumbers;

    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New client')];
    }

    /** The tabs were counted before a call was recorded. This is a new request, so they are counted again. */
    #[On('profile-updated')]
    public function refreshTabs(): void {}

    /** Employees cannot see clients without a person, so an admin has to give them to someone. */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'not_answering' => BusinessProfile::notAnsweringTab(ClientResource::getEloquentQuery()),
            ...(auth()->user()->isAdmin() ? ['unassigned' => Tab::make('Not assigned')
                ->badge(Client::whereNull('assigned_to')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('assigned_to'))] : []),
        ];
    }
}
