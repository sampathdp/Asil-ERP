<?php

use App\Modules\Warehouses\Http\Controllers\OpeningStockController as OS;
use App\Modules\Warehouses\Http\Controllers\WarehouseController as W;
use App\Modules\Warehouses\Http\Controllers\WarehouseLocationController as L;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('warehouses', [W::class, 'index'])->name('warehouses.index');
    Route::post('warehouses', [W::class, 'store'])->middleware('idempotent')->name('warehouses.store');
    Route::get('warehouses/{warehouse}', [W::class, 'show'])->name('warehouses.show');
    Route::put('warehouses/{warehouse}', [W::class, 'update'])->name('warehouses.update');
    Route::get('warehouses/{warehouse}/history', [W::class, 'history'])->name('warehouses.history');
    Route::post('warehouses/{warehouse}/activate', [W::class, 'activate'])->name('warehouses.activate');
    Route::post('warehouses/{warehouse}/deactivate', [W::class, 'deactivate'])->name('warehouses.deactivate');

    Route::scopeBindings()->group(function (): void {
        Route::get('warehouses/{warehouse}/locations', [L::class, 'index'])->name('warehouses.locations.index');
        Route::post('warehouses/{warehouse}/locations', [L::class, 'store'])->middleware('idempotent')->name('warehouses.locations.store');
        Route::put('warehouses/{warehouse}/locations/{location}', [L::class, 'update'])->name('warehouses.locations.update');

        Route::get('opening-stock-batches', [OS::class, 'index'])->name('opening-stock.index');
        Route::post('opening-stock-batches', [OS::class, 'store'])->middleware('idempotent')->name('opening-stock.store');
        Route::get('opening-stock-batches/{opening_stock_batch}', [OS::class, 'show'])->name('opening-stock.show');
        Route::put('opening-stock-batches/{opening_stock_batch}', [OS::class, 'update'])->name('opening-stock.update');
        Route::get('opening-stock-batches/{opening_stock_batch}/history', [OS::class, 'history'])->name('opening-stock.history');
        Route::post('opening-stock-batches/{opening_stock_batch}/lines', [OS::class, 'storeLine'])->middleware('idempotent')->name('opening-stock.lines.store');
        Route::put('opening-stock-batches/{opening_stock_batch}/lines/{line}', [OS::class, 'updateLine'])->name('opening-stock.lines.update');
        Route::delete('opening-stock-batches/{opening_stock_batch}/lines/{line}', [OS::class, 'destroyLine'])->name('opening-stock.lines.destroy');
        Route::post('opening-stock-batches/{opening_stock_batch}/submit', [OS::class, 'submit'])->name('opening-stock.submit');
        Route::post('opening-stock-batches/{opening_stock_batch}/reopen', [OS::class, 'reopen'])->name('opening-stock.reopen');
    });
});
