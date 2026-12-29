<?php

namespace App\Filament\Forms;

use App\Models\Document;
use Filament\Forms\Components\FileUpload;

/** Several photos or files at once, stored privately with their original names. */
class FilesUpload
{
    public static function make(string $directory): FileUpload
    {
        return FileUpload::make('files')
            ->label('Photos / files')
            ->multiple()
            ->disk(Document::DISK)
            ->directory($directory)
            ->visibility('private')
            ->storeFileNamesIn('file_names')
            ->acceptedFileTypes([
                'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf',
                'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/csv', 'text/plain',
            ])
            ->maxSize(12288)
            ->maxFiles(20)
            ->helperText('Up to 20 photos, PDF, Word or Excel files, 12 MB each.');
    }

    /**
     * @param  array<string, mixed>  $data  Submitted form data
     * @return array<string, string> Path on the private disk => original file name
     */
    public static function files(array $data): array
    {
        return collect($data['files'] ?? [])
            ->mapWithKeys(fn (string $path) => [$path => $data['file_names'][$path] ?? basename($path)])
            ->all();
    }
}
