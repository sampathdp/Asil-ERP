<?php

use App\Modules\Products\Http\Controllers\ProductCategoryController;
use App\Modules\Products\Http\Controllers\ProductController;
use App\Modules\Products\Http\Controllers\UnitOfMeasureController;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('product-categories', [ProductCategoryController::class, 'index'])->name('product-categories.index');
    Route::post('product-categories', [ProductCategoryController::class, 'store'])->middleware('idempotent')->name('product-categories.store');
    Route::put('product-categories/{product_category}', [ProductCategoryController::class, 'update'])->name('product-categories.update');

    Route::get('units-of-measure', [UnitOfMeasureController::class, 'index'])->name('units-of-measure.index');
    Route::post('units-of-measure', [UnitOfMeasureController::class, 'store'])->middleware('idempotent')->name('units-of-measure.store');
    Route::put('units-of-measure/{unit_of_measure}', [UnitOfMeasureController::class, 'update'])->name('units-of-measure.update');

    Route::get('products', [ProductController::class, 'index'])->name('products.index');
    Route::post('products', [ProductController::class, 'store'])->middleware('idempotent')->name('products.store');
    Route::get('products/{product}', [ProductController::class, 'show'])->name('products.show');
    Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::get('products/{product}/history', [ProductController::class, 'history'])->name('products.history');
    Route::post('products/{product}/activate', [ProductController::class, 'activate'])->name('products.activate');
    Route::post('products/{product}/deactivate', [ProductController::class, 'deactivate'])->name('products.deactivate');
});
