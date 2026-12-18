<?php

use App\Modules\Files\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::post('files', [FileController::class, 'store'])
        ->middleware(['throttle:uploads', 'idempotent'])->name('files.store');
    Route::get('files/{file}', [FileController::class, 'show'])->name('files.show');
    Route::get('files/{file}/download', [FileController::class, 'download'])->name('files.download');
});
