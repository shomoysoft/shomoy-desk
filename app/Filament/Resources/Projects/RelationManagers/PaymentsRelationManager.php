<?php

namespace App\Filament\Resources\Projects\RelationManagers;

use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Concerns\RefreshesOnFinanceUpdate;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Project;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

/** @property Project $ownerRecord */
class PaymentsRelationManager extends RelationManager
{
    use RefreshesOnFinanceUpdate;

    protected static string $relationship = 'payments';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(PaymentResource::formFields($this->ownerRecord));
    }

    public function table(Table $table): Table
    {
        return PaymentResource::table($table)
            ->headerActions([
                RecordPaymentAction::forProject()
                    ->record(fn () => $this->ownerRecord)
                    ->after(fn () => $this->dispatch('project-finance-updated')),
            ])
            ->filters([]);
    }
}
