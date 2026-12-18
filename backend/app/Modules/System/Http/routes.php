<?php

use App\Modules\Organization\OrganizationPermissions as P;
use App\Modules\System\Http\Controllers\DocumentSequenceController;
use App\Modules\System\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('health/live', [HealthController::class, 'live'])->name('health.live');
Route::get('health/ready', [HealthController::class, 'ready'])->middleware('throttle:60,1')->name('health.ready');

Route::middleware('authenticated')->group(function (): void {
    Route::get('document-sequences', [DocumentSequenceController::class, 'index'])
        ->middleware('can:'.P::SETTINGS_VIEW)->name('document-sequences.index');
    Route::put('document-sequences/{documentSequence}', [DocumentSequenceController::class, 'update'])
        ->middleware('can:'.P::SETTINGS_UPDATE)->name('document-sequences.update');
});
