<?php

use App\Modules\Imports\Http\Controllers\CostController as Costs;
use App\Modules\Imports\Http\Controllers\DashboardController as Dashboard;
use App\Modules\Imports\Http\Controllers\DocumentController as Documents;
use App\Modules\Imports\Http\Controllers\ExchangeRateController as Rates;
use App\Modules\Imports\Http\Controllers\LandedCostController as Landed;
use App\Modules\Imports\Http\Controllers\ReportController as Reports;
use App\Modules\Imports\Http\Controllers\ShipmentController as Shipments;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('imports')->name('imports.')->group(function (): void {
    Route::get('dashboard', [Dashboard::class, 'show'])->name('dashboard');
    Route::get('reports/{report}', [Reports::class, 'show'])->name('reports.show');

    Route::get('exchange-rates', [Rates::class, 'index'])->name('rates.index');
    Route::post('exchange-rates', [Rates::class, 'store'])->middleware('idempotent')->name('rates.store');
    Route::post('exchange-rates/{rate}/approve', [Rates::class, 'approve'])->middleware('idempotent')->name('rates.approve');
    Route::post('exchange-rates/{rate}/reject', [Rates::class, 'reject'])->name('rates.reject');

    Route::get('cost-categories', [Costs::class, 'categories'])->name('categories.index');
    Route::post('cost-categories', [Costs::class, 'storeCategory'])->name('categories.store');
    Route::put('cost-categories/{category}', [Costs::class, 'updateCategory'])->name('categories.update');

    Route::get('landed-costs', [Landed::class, 'all'])->name('landed-costs.all');

    Route::get('shipments', [Shipments::class, 'index'])->name('shipments.index');
    Route::post('shipments', [Shipments::class, 'store'])->middleware('idempotent')->name('shipments.store');

    Route::scopeBindings()->group(function (): void {
        Route::get('shipments/{shipment}', [Shipments::class, 'show'])->name('shipments.show');
        Route::put('shipments/{shipment}', [Shipments::class, 'update'])->name('shipments.update');
        Route::get('shipments/{shipment}/history', [Shipments::class, 'history'])->name('shipments.history');
        Route::get('shipments/{shipment}/audit', [Shipments::class, 'audit'])->name('shipments.audit');
        Route::post('shipments/{shipment}/submit', [Shipments::class, 'submit'])->name('shipments.submit');
        Route::post('shipments/{shipment}/approve', [Shipments::class, 'approve'])->middleware('idempotent')->name('shipments.approve');
        Route::post('shipments/{shipment}/reject', [Shipments::class, 'reject'])->name('shipments.reject');
        Route::post('shipments/{shipment}/transition', [Shipments::class, 'transition'])->name('shipments.transition');

        Route::post('shipments/{shipment}/purchase-orders', [Shipments::class, 'linkOrder'])->name('shipments.orders.link');
        Route::delete('shipments/{shipment}/purchase-orders/{order}', [Shipments::class, 'unlinkOrder'])->name('shipments.orders.unlink');
        Route::post('shipments/{shipment}/invoices', [Shipments::class, 'linkInvoice'])->name('shipments.invoices.link');
        Route::delete('shipments/{shipment}/invoices/{invoice}', [Shipments::class, 'unlinkInvoice'])->name('shipments.invoices.unlink');
        Route::post('shipments/{shipment}/receipts', [Shipments::class, 'linkReceipt'])->middleware('idempotent')->name('shipments.receipts.link');
        Route::delete('shipments/{shipment}/receipts/{receipt}', [Shipments::class, 'unlinkReceipt'])->name('shipments.receipts.unlink');

        Route::post('shipments/{shipment}/items', [Shipments::class, 'storeItem'])->middleware('idempotent')->name('shipments.items.store');
        Route::put('shipments/{shipment}/items/{item}', [Shipments::class, 'updateItem'])->name('shipments.items.update');
        Route::delete('shipments/{shipment}/items/{item}', [Shipments::class, 'destroyItem'])->name('shipments.items.destroy');

        Route::get('shipments/{shipment}/costs', [Costs::class, 'index'])->name('shipments.costs.index');
        Route::post('shipments/{shipment}/costs', [Costs::class, 'store'])->middleware('idempotent')->name('shipments.costs.store');
        Route::get('shipments/{shipment}/costs/{cost}', [Costs::class, 'show'])->name('shipments.costs.show');
        Route::put('shipments/{shipment}/costs/{cost}', [Costs::class, 'update'])->name('shipments.costs.update');
        Route::post('shipments/{shipment}/costs/{cost}/cancel', [Costs::class, 'cancel'])->name('shipments.costs.cancel');
        Route::post('shipments/{shipment}/costs/{cost}/review', [Costs::class, 'review'])->name('shipments.costs.review');

        Route::get('shipments/{shipment}/documents', [Documents::class, 'index'])->name('shipments.documents.index');
        Route::post('shipments/{shipment}/documents', [Documents::class, 'store'])->middleware('idempotent')->name('shipments.documents.store');
        Route::post('shipments/{shipment}/documents/{attachment}/remove', [Documents::class, 'remove'])->name('shipments.documents.remove');
        Route::get('shipments/{shipment}/documents/{attachment}/download', [Documents::class, 'download'])->name('shipments.documents.download');

        Route::get('shipments/{shipment}/landed-costs', [Landed::class, 'index'])->name('shipments.landed-costs.index');
        Route::post('shipments/{shipment}/landed-costs', [Landed::class, 'store'])->middleware('idempotent')->name('shipments.landed-costs.store');
        Route::get('shipments/{shipment}/landed-costs/{calculation}', [Landed::class, 'show'])->name('shipments.landed-costs.show');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/recalculate', [Landed::class, 'recalculate'])->name('shipments.landed-costs.recalculate');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/submit', [Landed::class, 'submit'])->middleware('idempotent')->name('shipments.landed-costs.submit');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/approve', [Landed::class, 'approve'])->middleware('idempotent')->name('shipments.landed-costs.approve');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/reject', [Landed::class, 'reject'])->name('shipments.landed-costs.reject');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/cancel', [Landed::class, 'cancel'])->name('shipments.landed-costs.cancel');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/post', [Landed::class, 'post'])->middleware('idempotent')->name('shipments.landed-costs.post');
        Route::post('shipments/{shipment}/landed-costs/{calculation}/reverse', [Landed::class, 'reverse'])->middleware('idempotent')->name('shipments.landed-costs.reverse');
    });
});
