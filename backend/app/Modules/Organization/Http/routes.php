<?php

use App\Modules\Organization\Http\Controllers\BranchController;
use App\Modules\Organization\Http\Controllers\OrganizationController;
use App\Modules\Organization\OrganizationPermissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('organization', [OrganizationController::class, 'show'])
        ->middleware('can:'.P::ORGANIZATION_VIEW)->name('organization.show');
    Route::put('organization', [OrganizationController::class, 'update'])
        ->middleware('can:'.P::ORGANIZATION_UPDATE)->name('organization.update');

    Route::get('organization/settings', [OrganizationController::class, 'settings'])
        ->middleware('can:'.P::SETTINGS_VIEW)->name('organization.settings.show');
    Route::put('organization/settings', [OrganizationController::class, 'updateSettings'])
        ->middleware('can:'.P::SETTINGS_UPDATE)->name('organization.settings.update');

    Route::apiResource('branches', BranchController::class)->except('destroy');
});
