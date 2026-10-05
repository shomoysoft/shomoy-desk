<?php

namespace App\Filament\Actions;

use App\Models\Document;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Proposal;
use App\Services\DocumentGenerator;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

/** "Generate PDF" actions: (re)build the document from current data, store it and download it. */
class PdfActions
{
    public static function proposal(): Action
    {
        return static::make('proposalPdf', fn (Proposal $record) => DocumentGenerator::proposal($record));
    }

    public static function paymentRequest(): Action
    {
        return static::make('paymentRequestPdf', fn (PaymentRequest $record) => DocumentGenerator::paymentRequest($record));
    }

    public static function receipt(): Action
    {
        return static::make('receiptPdf', fn (Payment $record) => DocumentGenerator::receipt($record))
            ->label('Receipt');
    }

    private static function make(string $name, callable $generate): Action
    {
        return Action::make($name)
            ->label('PDF')
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->tooltip('Generate the latest PDF, save it to the project documents and download it')
            ->action(function ($record) use ($generate) {
                /** @var Document $document */
                $document = $generate($record);

                return Storage::disk(Document::DISK)->download($document->file_path, $document->file_name);
            });
    }
}
