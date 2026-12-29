<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentRequest;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Policies\RecordPolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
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

        foreach ([Client::class, Project::class, Proposal::class, PaymentRequest::class, Payment::class, Document::class, Activity::class, Lead::class, DocumentRequest::class] as $model) {
            Gate::policy($model, RecordPolicy::class);
        }
    }
}
