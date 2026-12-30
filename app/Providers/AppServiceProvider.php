<?php

namespace App\Providers;

use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Proposal;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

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
    }
}
