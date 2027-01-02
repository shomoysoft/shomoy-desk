<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\LeadStage;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Shared\BusinessProfile;
use App\Filament\Resources\Shared\SearchesPhoneNumbers;
use App\Models\Lead;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ListLeads extends ListRecords
{
    use SearchesPhoneNumbers;

    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add lead')
                ->modalHeading('New lead')
                ->modalWidth(Width::ThreeExtraLarge)
                ->schema(LeadFields::form())
                ->successRedirectUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record])),
        ];
    }

    /** The tabs were counted before the status changed, so they have to be counted again. */
    public function updateTableColumnState(string $column, string $record, mixed $input): mixed
    {
        $result = parent::updateTableColumnState($column, $record, $input);
        unset($this->cachedTabs, $this->cachedSchemas['content']);

        return $result;
    }

    /** The tabs were counted before a call was recorded. This is a new request, so they are counted again. */
    #[On('profile-updated')]
    public function refreshTabs(): void {}

    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make('All'),
            // Everybody else sees little more than their own leads anyway.
            ...(auth()->user()->isAdmin() ? ['mine' => Tab::make('My leads')
                ->icon(Heroicon::OutlinedUser)
                ->badge(Lead::query()->where('assigned_to', auth()->id())->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('assigned_to', auth()->id()))] : []),
            'upcoming' => Tab::make('Upcoming')
                ->badge(LeadResource::getEloquentQuery()->upcoming()->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->upcoming()),
            'not_answering' => BusinessProfile::notAnsweringTab(LeadResource::getEloquentQuery()),
        ];
        $counts = LeadResource::getEloquentQuery()->toBase()->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage');

        // A status without leads would only take up room. The open tab stays, also after its last lead got another status.
        foreach (LeadStage::cases() as $stage) {
            if ($counts->has($stage->value) || $this->activeTab === $stage->value) {
                $tabs[$stage->value] = Tab::make($stage->getLabel())
                    ->badge($counts->get($stage->value))
                    ->badgeColor($stage->getColor())
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('stage', $stage));
            }
        }

        // Employees cannot see these, so an admin has to give them to someone.
        if (auth()->user()->isAdmin()) {
            $tabs['unassigned'] = Tab::make('Not assigned')
                ->badge(Lead::query()->whereNull('assigned_to')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('assigned_to'));
        }

        return $tabs;
    }
}
