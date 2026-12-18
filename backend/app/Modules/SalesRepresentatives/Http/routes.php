<?php

use App\Modules\SalesRepresentatives\Http\Controllers\SalesRepresentativeController as C;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('sales-representatives', [C::class, 'index'])->name('sales-representatives.index');
    Route::post('sales-representatives', [C::class, 'store'])->middleware('idempotent')->name('sales-representatives.store');
    Route::get('sales-representatives/{sales_representative}', [C::class, 'show'])->name('sales-representatives.show');
    Route::put('sales-representatives/{sales_representative}', [C::class, 'update'])->name('sales-representatives.update');
    Route::get('sales-representatives/{sales_representative}/history', [C::class, 'history'])->name('sales-representatives.history');

    foreach (['approve', 'reject', 'resubmit', 'deactivate', 'activate'] as $transition) {
        Route::post("sales-representatives/{sales_representative}/{$transition}", [C::class, $transition])
            ->name("sales-representatives.{$transition}");
    }
});
