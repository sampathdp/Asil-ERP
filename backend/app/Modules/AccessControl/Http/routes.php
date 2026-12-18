<?php

use App\Modules\AccessControl\AccessControlPermissions as P;
use App\Modules\AccessControl\Http\Controllers\PermissionController;
use App\Modules\AccessControl\Http\Controllers\RoleController;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('permissions', [PermissionController::class, 'index'])
        ->middleware('can:'.P::ROLES_VIEW)->name('permissions.index');

    Route::get('roles', [RoleController::class, 'index'])->middleware('can:'.P::ROLES_VIEW)->name('roles.index');
    Route::post('roles', [RoleController::class, 'store'])->middleware('can:'.P::ROLES_CREATE)->name('roles.store');
    Route::get('roles/{role}', [RoleController::class, 'show'])->middleware('can:'.P::ROLES_VIEW)->name('roles.show');
    Route::put('roles/{role}', [RoleController::class, 'update'])->middleware('can:'.P::ROLES_UPDATE)->name('roles.update');
    Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware('can:'.P::ROLES_DELETE)->name('roles.destroy');
});
