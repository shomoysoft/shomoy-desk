<?php

namespace App\Filament\Resources\PaymentRequests\Pages;

use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Models\PaymentRequest;
use App\Services\DocumentGenerator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreatePaymentRequest extends CreateRecord
{
    protected static string $resource = PaymentRequestResource::class;

    protected function afterCreate(): void
    {
        /** @var PaymentRequest $request */
        $request = $this->getRecord();
        $document = DocumentGenerator::paymentRequest($request);

        Notification::make()
            ->title("Proforma invoice {$request->number} generated")
            ->success()
            ->actions([Action::make('download')->label('Download PDF')->url($document->downloadUrl())->button()])
            ->persistent()
            ->send();
    }

    protected function getCreatedNotification(): ?Notification
    {
        return null;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
