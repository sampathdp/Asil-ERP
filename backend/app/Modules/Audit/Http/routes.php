<?php

use App\Modules\Audit\AuditPermissions;
use App\Modules\Audit\Http\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('audit-logs', [AuditLogController::class, 'index'])
        ->middleware('can:'.AuditPermissions::VIEW)->name('audit-logs.index');
    Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])
        ->middleware('can:'.AuditPermissions::VIEW)->name('audit-logs.show');
});
