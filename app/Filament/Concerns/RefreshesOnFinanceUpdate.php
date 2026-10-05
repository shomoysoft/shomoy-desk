<?php

namespace App\Filament\Concerns;

use Livewire\Attributes\On;

/**
 * Re-renders the component when any part of the project page records a payment
 * or payment request, so totals and tables stay in sync without a reload.
 */
trait RefreshesOnFinanceUpdate
{
    #[On('project-finance-updated')]
    public function refreshAfterFinanceUpdate(): void
    {
        if (method_exists($this, 'getOwnerRecord')) {
            $this->getOwnerRecord()->refresh();
        } elseif (method_exists($this, 'getRecord')) {
            $this->getRecord()->refresh();
        }
    }
}
