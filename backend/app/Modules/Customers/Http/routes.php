<?php

use App\Modules\Customers\Http\Controllers\CustomerController as C;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('customers', [C::class, 'index'])->name('customers.index');
    Route::post('customers', [C::class, 'store'])->middleware('idempotent')->name('customers.store');
    Route::get('customers/{customer}', [C::class, 'show'])->name('customers.show');
    Route::put('customers/{customer}', [C::class, 'update'])->name('customers.update');
    Route::get('customers/{customer}/history', [C::class, 'history'])->name('customers.history');
    Route::get('customers/{customer}/assignments', [C::class, 'assignments'])->name('customers.assignments');
    Route::post('customers/{customer}/reassign', [C::class, 'reassign'])->name('customers.reassign');
    Route::put('customers/{customer}/credit-terms', [C::class, 'creditTerms'])->name('customers.credit-terms');

    foreach (['approve', 'reject', 'resubmit', 'deactivate', 'activate'] as $transition) {
        Route::post("customers/{customer}/{$transition}", [C::class, $transition])->name("customers.{$transition}");
    }
});
