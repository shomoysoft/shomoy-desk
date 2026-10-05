<?php

namespace App\Filament\Resources\PaymentRequests\Pages;

use App\Filament\Actions\PdfActions;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPaymentRequest extends EditRecord
{
    protected static string $resource = PaymentRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PdfActions::paymentRequest(),
            DeleteAction::make()->visible(fn () => $this->getRecord()->payments()->doesntExist()),
        ];
    }

    protected function afterSave(): void
    {
        // Amount or status may have changed relative to recorded payments.
        $this->getRecord()->refreshStatus();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
