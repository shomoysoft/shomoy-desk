<?php

namespace App\Providers;

use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Proposal;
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
            'proposal' => Proposal::class,
            'payment_request' => PaymentRequest::class,
            'payment' => Payment::class,
        ]);
    }
}
