<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Actions\PdfActions;
use App\Filament\Resources\Payments\PaymentResource;
use App\Services\DocumentGenerator;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPayment extends EditRecord
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PdfActions::receipt(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        // Keep the stored receipt in line with the corrected payment.
        DocumentGenerator::receipt($this->getRecord()->refresh());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
