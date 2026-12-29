<?php

namespace App\Services;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Models\Activity;
use App\Models\Document;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Support\PdfLogo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Renders proposals, proforma invoices (payment requests) and receipts to PDF,
 * stores them in the project's folder and records them as project documents.
 */
class DocumentGenerator
{
    public static function proposal(Proposal $proposal): Document
    {
        $proposal->loadMissing('project.client');

        return static::generate(
            record: $proposal,
            project: $proposal->project,
            view: 'pdf.proposal',
            data: ['proposal' => $proposal],
            category: DocumentCategory::Proposal,
            title: "Proposal {$proposal->number}",
            number: $proposal->number,
        );
    }

    public static function paymentRequest(PaymentRequest $request): Document
    {
        $request->loadMissing('project.client', 'project.payments');

        return static::generate(
            record: $request,
            project: $request->project,
            view: 'pdf.payment-request',
            data: ['request' => $request],
            category: DocumentCategory::PaymentRequest,
            title: "Proforma Invoice {$request->number}",
            number: $request->number,
        );
    }

    public static function receipt(Payment $payment): Document
    {
        $payment->loadMissing('project.client', 'project.payments', 'paymentRequest', 'receiver');

        return static::generate(
            record: $payment,
            project: $payment->project,
            view: 'pdf.receipt',
            data: ['payment' => $payment],
            category: DocumentCategory::Receipt,
            title: "Payment Receipt {$payment->receipt_number}",
            number: $payment->receipt_number,
        );
    }

    private static function generate(
        Model $record,
        Project $project,
        string $view,
        array $data,
        DocumentCategory $category,
        string $title,
        string $number,
    ): Document {
        $pdf = Pdf::loadView($view, [
            ...$data,
            'project' => $project,
            'logoPath' => static::logoPath(),
            'signaturePath' => static::signaturePath(),
        ])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true);

        $fileName = "{$number}.pdf";
        $path = $project->storageFolder().'/'.str($category->value)->plural().'/'.$fileName;

        Storage::disk(Document::DISK)->put($path, $pdf->output());

        /** @var Document|null $existing */
        $existing = $record->document;

        $document = $existing ?? new Document;
        $document->fill([
            'project_id' => $project->id,
            'client_id' => $project->client_id,
            'category' => $category,
            'title' => $title,
            'file_path' => $path,
            'file_name' => $fileName,
        ]);
        $document->documentable()->associate($record);
        // Path is unchanged on regeneration, so refresh the size explicitly.
        $document->size = Storage::disk(Document::DISK)->size($path);
        $document->mime_type = 'application/pdf';
        $document->save();

        Activity::log(
            ($existing ? 'Regenerated ' : 'Generated ').$title,
            ActivityType::Document,
            project: $project,
        );

        return $document;
    }

    private static function logoPath(): ?string
    {
        $logo = setting('logo');

        if ($logo && Storage::disk('public')->exists($logo)) {
            return PdfLogo::for(Storage::disk('public')->path($logo));
        }

        return file_exists(public_path('images/logo.png')) ? public_path('images/logo.png') : null;
    }

    private static function signaturePath(): ?string
    {
        $signature = setting('signature');
        $disk = Storage::disk(Document::DISK);

        return $signature && $disk->exists($signature) ? $disk->path($signature) : null;
    }
}
