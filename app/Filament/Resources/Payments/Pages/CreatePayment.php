<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Resources\Payments\PaymentResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreatePayment extends CreateRecord
{
    protected static string $resource = PaymentResource::class;

    protected static ?string $title = 'Record payment';

    protected function afterCreate(): void
    {
        RecordPaymentAction::notifyWithReceipt($this->getRecord());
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
