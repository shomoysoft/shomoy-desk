<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

// Earlier addresses of the tasks page. Meetings and follow-ups are on the dashboard now.
Route::redirect('/activities', '/');
Route::redirect('/tasks', '/');

// The Filament panel is served from the site root, so its DocumentResource owns
// /documents/*. File routes live under /files to avoid clashing with it.
Route::middleware('auth')->group(function () {
    Route::get('/files/{document}', [DocumentController::class, 'show'])->name('documents.show');
    Route::get('/files/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
});
