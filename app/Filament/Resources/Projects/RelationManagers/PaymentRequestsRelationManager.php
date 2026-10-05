<?php

namespace App\Filament\Resources\Projects\RelationManagers;

use App\Filament\Concerns\RefreshesOnFinanceUpdate;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Services\DocumentGenerator;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** @property Project $ownerRecord */
class PaymentRequestsRelationManager extends RelationManager
{
    use RefreshesOnFinanceUpdate;

    protected static string $relationship = 'paymentRequests';

    protected static ?string $title = 'Payment requests';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(PaymentRequestResource::formFields($this->ownerRecord));
    }

    public function table(Table $table): Table
    {
        return PaymentRequestResource::table($table)
            ->modifyQueryUsing(fn ($query) => $query->with('payments'))
            ->headerActions([
                CreateAction::make()
                    ->label('New payment request')
                    ->icon(Heroicon::OutlinedPlus)
                    ->after(function (PaymentRequest $record) {
                        DocumentGenerator::paymentRequest($record);
                        $this->dispatch('project-finance-updated');
                    }),
            ])
            ->filters([]);
    }
}
