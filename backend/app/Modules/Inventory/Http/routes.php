<?php

use App\Modules\Inventory\Http\Controllers\InventoryDashboardController as Dashboard;
use App\Modules\Inventory\Http\Controllers\InventoryReportController as Reports;
use App\Modules\Inventory\Http\Controllers\OpeningStockPostingController as OpeningStock;
use App\Modules\Inventory\Http\Controllers\StockAdjustmentController as Adjustments;
use App\Modules\Inventory\Http\Controllers\StockBalanceController as Balances;
use App\Modules\Inventory\Http\Controllers\StockLedgerController as Ledger;
use App\Modules\Inventory\Http\Controllers\StockTransferController as Transfers;
use App\Modules\Inventory\InventoryPermissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->group(function (): void {
    Route::get('inventory/summary', [Dashboard::class, 'summary'])->middleware('can:'.P::VIEW)->name('inventory.summary');
    Route::get('stock-balances', [Balances::class, 'index'])->middleware('can:'.P::VIEW)->name('stock-balances.index');

    Route::get('stock-movements', [Ledger::class, 'movements'])->name('stock-movements.index');
    Route::get('stock-movements/{stock_movement}', [Ledger::class, 'movement'])->name('stock-movements.show');
    Route::get('stock-postings', [Ledger::class, 'postings'])->name('stock-postings.index');
    Route::get('stock-postings/{stock_posting}', [Ledger::class, 'posting'])->name('stock-postings.show');

    Route::get('opening-stock-batches/{opening_stock_batch}/posting-review', [OpeningStock::class, 'review'])->name('opening-stock.posting-review');
    Route::post('opening-stock-batches/{opening_stock_batch}/post', [OpeningStock::class, 'post'])->middleware('idempotent')->name('opening-stock.post');
    Route::post('opening-stock-batches/{opening_stock_batch}/reverse', [OpeningStock::class, 'reverse'])->middleware('idempotent')->name('opening-stock.reverse');

    Route::scopeBindings()->group(function (): void {
        Route::get('stock-adjustments', [Adjustments::class, 'index'])->name('stock-adjustments.index');
        Route::post('stock-adjustments', [Adjustments::class, 'store'])->middleware('idempotent')->name('stock-adjustments.store');
        Route::get('stock-adjustments/{stock_adjustment}', [Adjustments::class, 'show'])->name('stock-adjustments.show');
        Route::put('stock-adjustments/{stock_adjustment}', [Adjustments::class, 'update'])->name('stock-adjustments.update');
        Route::get('stock-adjustments/{stock_adjustment}/history', [Adjustments::class, 'history'])->name('stock-adjustments.history');
        Route::post('stock-adjustments/{stock_adjustment}/lines', [Adjustments::class, 'storeLine'])->middleware('idempotent')->name('stock-adjustments.lines.store');
        Route::put('stock-adjustments/{stock_adjustment}/lines/{line}', [Adjustments::class, 'updateLine'])->name('stock-adjustments.lines.update');
        Route::delete('stock-adjustments/{stock_adjustment}/lines/{line}', [Adjustments::class, 'destroyLine'])->name('stock-adjustments.lines.destroy');
        Route::post('stock-adjustments/{stock_adjustment}/submit', [Adjustments::class, 'submit'])->name('stock-adjustments.submit');
        Route::post('stock-adjustments/{stock_adjustment}/cancel', [Adjustments::class, 'cancel'])->name('stock-adjustments.cancel');
        Route::post('stock-adjustments/{stock_adjustment}/approve', [Adjustments::class, 'approve'])->middleware('idempotent')->name('stock-adjustments.approve');
        Route::post('stock-adjustments/{stock_adjustment}/reject', [Adjustments::class, 'reject'])->name('stock-adjustments.reject');
        Route::post('stock-adjustments/{stock_adjustment}/reverse', [Adjustments::class, 'reverse'])->middleware('idempotent')->name('stock-adjustments.reverse');

        Route::get('stock-transfers', [Transfers::class, 'index'])->name('stock-transfers.index');
        Route::post('stock-transfers', [Transfers::class, 'store'])->middleware('idempotent')->name('stock-transfers.store');
        Route::get('stock-transfers/{stock_transfer}', [Transfers::class, 'show'])->name('stock-transfers.show');
        Route::put('stock-transfers/{stock_transfer}', [Transfers::class, 'update'])->name('stock-transfers.update');
        Route::get('stock-transfers/{stock_transfer}/history', [Transfers::class, 'history'])->name('stock-transfers.history');
        Route::post('stock-transfers/{stock_transfer}/lines', [Transfers::class, 'storeLine'])->middleware('idempotent')->name('stock-transfers.lines.store');
        Route::put('stock-transfers/{stock_transfer}/lines/{line}', [Transfers::class, 'updateLine'])->name('stock-transfers.lines.update');
        Route::delete('stock-transfers/{stock_transfer}/lines/{line}', [Transfers::class, 'destroyLine'])->name('stock-transfers.lines.destroy');
        Route::post('stock-transfers/{stock_transfer}/submit', [Transfers::class, 'submit'])->name('stock-transfers.submit');
        Route::post('stock-transfers/{stock_transfer}/cancel', [Transfers::class, 'cancel'])->name('stock-transfers.cancel');
        Route::post('stock-transfers/{stock_transfer}/approve', [Transfers::class, 'approve'])->name('stock-transfers.approve');
        Route::post('stock-transfers/{stock_transfer}/reject', [Transfers::class, 'reject'])->name('stock-transfers.reject');
        Route::post('stock-transfers/{stock_transfer}/dispatch', [Transfers::class, 'dispatchTransfer'])->middleware('idempotent')->name('stock-transfers.dispatch');
        Route::post('stock-transfers/{stock_transfer}/receipts', [Transfers::class, 'receive'])->middleware('idempotent')->name('stock-transfers.receive');
        Route::post('stock-transfers/{stock_transfer}/close-short', [Transfers::class, 'closeShort'])->middleware('idempotent')->name('stock-transfers.close-short');
    });

    Route::prefix('inventory-reports')->middleware('can:'.P::VIEW_REPORTS)->name('inventory-reports.')->group(function (): void {
        Route::get('current-stock', [Reports::class, 'currentStock'])->name('current-stock');
        Route::get('warehouse-stock', [Reports::class, 'warehouseStock'])->name('warehouse-stock');
        Route::get('location-stock', [Balances::class, 'index'])->name('location-stock');
        Route::get('movements', [Reports::class, 'movements'])->name('movements');
        Route::get('adjustments', [Reports::class, 'adjustments'])->name('adjustments');
        Route::get('opening-stock', [Reports::class, 'openingStock'])->name('opening-stock');
        Route::get('transfers', [Reports::class, 'transfers'])->name('transfers');
        Route::get('valuation', [Reports::class, 'valuation'])->name('valuation');
    });
});
