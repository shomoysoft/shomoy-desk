<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves private documents to signed-in users whose role allows it. */
class DocumentController extends Controller
{
    public function show(Document $document): StreamedResponse
    {
        Gate::authorize('view', $document);

        return $this->disk($document)->response($document->file_path, $document->file_name, [
            'Content-Type' => $document->mime_type ?? 'application/octet-stream',
        ]);
    }

    public function download(Document $document): StreamedResponse
    {
        Gate::authorize('view', $document);

        return $this->disk($document)->download($document->file_path, $document->file_name);
    }

    private function disk(Document $document)
    {
        $disk = Storage::disk(Document::DISK);

        abort_unless($disk->exists($document->file_path), 404, 'The file is missing from storage.');

        return $disk;
    }
}
