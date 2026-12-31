<?php

namespace App\Providers;

use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Proposal;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Short names in documents.documentable_type instead of class names.
        Relation::enforceMorphMap([
            'user' => User::class,
            'proposal' => Proposal::class,
            'payment_request' => PaymentRequest::class,
            'payment' => Payment::class,
        ]);

        // The same dropdown everywhere, instead of the plain one of the browser.
        Select::configureUsing(fn (Select $select) => $select->native(false));
        DatePicker::configureUsing(fn (DatePicker $picker) => $picker->closeOnDateSelection());
        SelectFilter::configureUsing(fn (SelectFilter $filter) => $filter->native(false));

        $this->addToTables();
    }

    /** The number of rows per page in the toolbar, and a spinner while the rows change. */
    private function addToTables(): void
    {
        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_SEARCH_BEFORE, function (): string {
            $page = Livewire::current();
            $table = $page->getTable();

            return $table->isPaginated()
                ? view('filament.per-page', ['current' => $page->tableRecordsPerPage, 'options' => $table->getPaginationPageOptions()])->render()
                : '';
        });

        FilamentView::registerRenderHook(TablesRenderHook::CONTENT_BEFORE, fn (): string => '<div wire:loading.flex.delay wire:target="'
            .implode(',', [...Table::LOADING_TARGETS, 'activeTab']).'" class="table-loading" role="status" aria-label="Loading"></div>');
    }
}
