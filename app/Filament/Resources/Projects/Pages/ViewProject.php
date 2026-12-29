<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Enums\ProjectStatus;
use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Concerns\RefreshesOnFinanceUpdate;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Services\DocumentGenerator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/** The project profile: summary, finance, and tabs for billing, documents and timeline. */
class ViewProject extends ViewRecord
{
    use RefreshesOnFinanceUpdate;

    protected static string $resource = ProjectResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->code;
    }

    public function getSubheading(): ?string
    {
        return $this->getRecord()->client->company_name;
    }

    protected function getHeaderActions(): array
    {
        return [
            RecordPaymentAction::forProject()
                ->after(fn () => $this->refreshFinance()),

            Action::make('newPaymentRequest')
                ->authorize(fn () => auth()->user()->can('create', PaymentRequest::class))
                ->label('Payment request')
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->color('warning')
                ->modalHeading('New payment request (proforma invoice)')
                ->modalSubmitActionLabel('Create & generate PDF')
                ->schema(fn (Project $record) => PaymentRequestResource::formFields($record))
                ->action(function (Project $record, array $data) {
                    $request = PaymentRequest::create([...$data, 'project_id' => $record->id]);
                    $document = DocumentGenerator::paymentRequest($request);

                    Notification::make()
                        ->title("Payment request {$request->number} created")
                        ->success()
                        ->actions([
                            Action::make('download')->label('Download PDF')->url($document->downloadUrl())->button(),
                        ])
                        ->persistent()
                        ->send();

                    $this->refreshFinance();
                }),

            ActionGroup::make([
                Action::make('newProposal')
                    ->authorize(fn () => auth()->user()->can('create', Proposal::class))
                    ->label('New proposal')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->url(fn (Project $record) => ProposalResource::getUrl('create', ['project_id' => $record->id])),
                Action::make('changeStatus')
                    ->authorize('update')
                    ->label('Change status')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->fillForm(fn (Project $record) => ['status' => $record->status])
                    ->schema([
                        Select::make('status')->options(ProjectStatus::class)->required()->native(false),
                    ])
                    ->action(function (Project $record, array $data) {
                        $record->update(['status' => $data['status']]);
                        $this->refreshFinance();
                    }),
                EditAction::make(),
            ])->button()->label('More')->color('gray'),
        ];
    }

    /** Re-read cached totals so the Finance section and relation managers show fresh numbers. */
    private function refreshFinance(): void
    {
        $this->getRecord()->refresh();
        $this->dispatch('project-finance-updated');
    }
}
