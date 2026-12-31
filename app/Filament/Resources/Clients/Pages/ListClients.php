<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Shared\SearchesPhoneNumbers;
use App\Models\Client;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListClients extends ListRecords
{
    use SearchesPhoneNumbers;

    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New client')];
    }

    /** Employees cannot see clients without a person, so an admin has to give them to someone. */
    public function getTabs(): array
    {
        return auth()->user()->isAdmin() ? [
            'all' => Tab::make('All'),
            'unassigned' => Tab::make('Not assigned')
                ->badge(Client::whereNull('assigned_to')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('assigned_to')),
        ] : [];
    }
}
