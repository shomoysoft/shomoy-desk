<?php

namespace App\Filament\Actions;

use App\Enums\PaymentMethod;
use App\Enums\PaymentRequestStatus;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Services\DocumentGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * "Record payment" for a payment request or a project: saves the payment,
 * generates the money receipt and offers it for download.
 */
class RecordPaymentAction
{
    public static function forPaymentRequest(): Action
    {
        return static::base('recordPayment')
            ->visible(fn (PaymentRequest $record) => in_array($record->status, PaymentRequestStatus::open(), true))
            ->fillForm(fn (PaymentRequest $record) => [
                'amount' => $record->balance(),
                'method' => PaymentMethod::BankTransfer->value,
                'paid_at' => today(),
            ])
            ->action(fn (PaymentRequest $record, array $data) => static::save([
                ...$data,
                'project_id' => $record->project_id,
                'payment_request_id' => $record->id,
            ]));
    }

    public static function forProject(): Action
    {
        return static::base('recordProjectPayment')
            ->fillForm(fn (Project $record) => [
                'payment_request_id' => $record->openPaymentRequests()->orderBy('issue_date')->value('id'),
                'amount' => $record->openPaymentRequests()->orderBy('issue_date')->first()?->balance()
                    ?: (auth()->user()->canSeeMoney() ? $record->outstanding() : null) ?: null,
                'method' => PaymentMethod::BankTransfer->value,
                'paid_at' => today(),
            ])
            ->schema(fn (Project $record) => [
                Select::make('payment_request_id')
                    ->label('Against payment request')
                    ->options($record->openPaymentRequests()->get()->mapWithKeys(fn (PaymentRequest $r) => [$r->id => $r->label()]))
                    ->placeholder('None (general payment)')
                    ->native(false),
                ...static::fields(),
            ])
            ->action(fn (Project $record, array $data) => static::save([...$data, 'project_id' => $record->id]));
    }

    /** Shared payment fields. */
    public static function fields(): array
    {
        return [
            TextInput::make('amount')->numeric()->prefix('৳')->minValue(1)->required(),
            Select::make('method')->options(PaymentMethod::class)->required()->native(false),
            TextInput::make('reference')->label('Transaction / reference no.')->placeholder('Bank ref, bKash TrxID, cheque no.')->maxLength(255),
            DatePicker::make('paid_at')->label('Payment date')->required()->native(false)->maxDate(today()),
            Textarea::make('notes')->rows(2)->columnSpanFull(),
        ];
    }

    private static function base(string $name): Action
    {
        return Action::make($name)
            ->authorize(fn () => auth()->user()->can('create', Payment::class))
            ->label('Record payment')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalHeading('Record payment received')
            ->modalSubmitActionLabel('Save & generate receipt')
            ->schema(static::fields());
    }

    private static function save(array $data): void
    {
        $payment = Payment::create($data);
        static::notifyWithReceipt($payment);
    }

    /** Generate the receipt and show a notification with a download button. */
    public static function notifyWithReceipt(Payment $payment): void
    {
        $document = DocumentGenerator::receipt($payment);

        Notification::make()
            ->title('Payment of '.taka($payment->amount).' recorded')
            ->body("Receipt {$payment->receipt_number} was generated and saved to the project documents.")
            ->success()
            ->actions([
                Action::make('download')
                    ->label('Download receipt')
                    ->url($document->downloadUrl())
                    ->button(),
                Action::make('view')
                    ->label('Open')
                    ->url($document->viewUrl(), shouldOpenInNewTab: true)
                    ->link(),
            ])
            ->persistent()
            ->send();
    }
}
