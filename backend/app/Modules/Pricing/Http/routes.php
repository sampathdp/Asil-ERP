<?php

use App\Modules\Pricing\Http\Controllers\ProductPriceController as C;
use App\Modules\Pricing\PricingPermissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('price-list', [C::class, 'priceList'])->middleware('can:'.P::VIEW)->name('price-list.index');
    Route::get('products/{product}/prices', [C::class, 'show'])->name('products.prices.show');
    Route::get('products/{product}/price-history', [C::class, 'history'])->name('products.prices.history');
    Route::post('products/{product}/prices', [C::class, 'store'])->middleware('idempotent')->name('products.prices.store');
});
