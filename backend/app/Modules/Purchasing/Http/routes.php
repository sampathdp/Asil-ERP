<?php

use App\Modules\Purchasing\Http\Controllers\GoodsReceiptController as Grn;
use App\Modules\Purchasing\Http\Controllers\PurchaseOrderController as Orders;
use App\Modules\Purchasing\Http\Controllers\PurchasingReportController as Reports;
use App\Modules\Purchasing\Http\Controllers\SupplierCreditNoteController as Notes;
use App\Modules\Purchasing\Http\Controllers\SupplierInvoiceController as Invoices;
use App\Modules\Purchasing\Http\Controllers\SupplierPaymentController as Payments;
use App\Modules\Purchasing\PurchasingPermissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('purchasing')->name('purchasing.')->group(function (): void {
    Route::scopeBindings()->group(function (): void {
        Route::get('purchase-orders', [Orders::class, 'index'])->name('orders.index');
        Route::post('purchase-orders', [Orders::class, 'store'])->middleware('idempotent')->name('orders.store');
        Route::get('purchase-orders/{purchase_order}', [Orders::class, 'show'])->name('orders.show');
        Route::put('purchase-orders/{purchase_order}', [Orders::class, 'update'])->name('orders.update');
        Route::get('purchase-orders/{purchase_order}/approvals', [Orders::class, 'approvals'])->name('orders.approvals');
        Route::get('purchase-orders/{purchase_order}/history', [Orders::class, 'history'])->name('orders.history');
        Route::post('purchase-orders/{purchase_order}/submit', [Orders::class, 'submit'])->name('orders.submit');
        Route::post('purchase-orders/{purchase_order}/approve', [Orders::class, 'approve'])->middleware('idempotent')->name('orders.approve');
        Route::post('purchase-orders/{purchase_order}/reject', [Orders::class, 'reject'])->name('orders.reject');
        Route::post('purchase-orders/{purchase_order}/cancel', [Orders::class, 'cancel'])->name('orders.cancel');
        Route::post('purchase-orders/{purchase_order}/close', [Orders::class, 'close'])->name('orders.close');
        Route::get('purchase-orders/{purchase_order}/revisions', [Orders::class, 'revisions'])->name('orders.revisions.index');
        Route::post('purchase-orders/{purchase_order}/revisions', [Orders::class, 'requestRevision'])->middleware('idempotent')->name('orders.revisions.store');
        Route::post('purchase-orders/{purchase_order}/revisions/{revision}/approve', [Orders::class, 'approveRevision'])->middleware('idempotent')->name('orders.revisions.approve');
        Route::post('purchase-orders/{purchase_order}/revisions/{revision}/reject', [Orders::class, 'rejectRevision'])->name('orders.revisions.reject');
        Route::post('purchase-orders/{purchase_order}/revisions/{revision}/cancel', [Orders::class, 'cancelRevision'])->name('orders.revisions.cancel');

        Route::get('goods-received-notes', [Grn::class, 'index'])->name('grn.index');
        Route::post('goods-received-notes', [Grn::class, 'store'])->middleware('idempotent')->name('grn.store');
        Route::get('goods-received-notes/{goods_received_note}', [Grn::class, 'show'])->name('grn.show');
        Route::put('goods-received-notes/{goods_received_note}', [Grn::class, 'update'])->name('grn.update');
        Route::get('goods-received-notes/{goods_received_note}/stock-impact', [Grn::class, 'stockImpact'])->name('grn.stock-impact');
        Route::get('goods-received-notes/{goods_received_note}/approvals', [Grn::class, 'approvals'])->name('grn.approvals');
        Route::get('goods-received-notes/{goods_received_note}/history', [Grn::class, 'history'])->name('grn.history');
        Route::post('goods-received-notes/{goods_received_note}/submit', [Grn::class, 'submit'])->name('grn.submit');
        Route::post('goods-received-notes/{goods_received_note}/approve', [Grn::class, 'approve'])->middleware('idempotent')->name('grn.approve');
        Route::post('goods-received-notes/{goods_received_note}/cancel', [Grn::class, 'cancel'])->name('grn.cancel');
        Route::post('goods-received-notes/{goods_received_note}/post', [Grn::class, 'post'])->middleware('idempotent')->name('grn.post');
        Route::post('goods-received-notes/{goods_received_note}/reverse', [Grn::class, 'reverse'])->middleware('idempotent')->name('grn.reverse');

        Route::get('supplier-invoices', [Invoices::class, 'index'])->name('invoices.index');
        Route::post('supplier-invoices', [Invoices::class, 'store'])->middleware('idempotent')->name('invoices.store');
        Route::get('supplier-invoices/{supplier_invoice}', [Invoices::class, 'show'])->name('invoices.show');
        Route::put('supplier-invoices/{supplier_invoice}', [Invoices::class, 'update'])->name('invoices.update');
        Route::get('supplier-invoices/{supplier_invoice}/approvals', [Invoices::class, 'approvals'])->name('invoices.approvals');
        Route::get('supplier-invoices/{supplier_invoice}/history', [Invoices::class, 'history'])->name('invoices.history');
        Route::post('supplier-invoices/{supplier_invoice}/submit', [Invoices::class, 'submit'])->name('invoices.submit');
        Route::post('supplier-invoices/{supplier_invoice}/rematch', [Invoices::class, 'rematch'])->name('invoices.rematch');
        Route::post('supplier-invoices/{supplier_invoice}/approve', [Invoices::class, 'approve'])->middleware('idempotent')->name('invoices.approve');
        Route::post('supplier-invoices/{supplier_invoice}/reject', [Invoices::class, 'reject'])->name('invoices.reject');
        Route::post('supplier-invoices/{supplier_invoice}/dispute', [Invoices::class, 'dispute'])->name('invoices.dispute');
        Route::post('supplier-invoices/{supplier_invoice}/cancel', [Invoices::class, 'cancel'])->name('invoices.cancel');
        Route::post('supplier-invoices/{supplier_invoice}/post', [Invoices::class, 'post'])->middleware('idempotent')->name('invoices.post');
        Route::post('supplier-invoices/{supplier_invoice}/reverse', [Invoices::class, 'reverse'])->middleware('idempotent')->name('invoices.reverse');

        Route::get('supplier-payments', [Payments::class, 'index'])->name('payments.index');
        Route::post('supplier-payments', [Payments::class, 'store'])->middleware('idempotent')->name('payments.store');
        Route::get('supplier-payments/{supplier_payment}', [Payments::class, 'show'])->name('payments.show');
        Route::put('supplier-payments/{supplier_payment}', [Payments::class, 'update'])->name('payments.update');
        Route::get('supplier-payments/{supplier_payment}/approvals', [Payments::class, 'approvals'])->name('payments.approvals');
        Route::get('supplier-payments/{supplier_payment}/history', [Payments::class, 'history'])->name('payments.history');
        Route::post('supplier-payments/{supplier_payment}/allocations', [Payments::class, 'allocate'])->middleware('idempotent')->name('payments.allocate');
        Route::post('supplier-payments/{supplier_payment}/allocations/{allocation}/release', [Payments::class, 'releaseAllocation'])->name('payments.allocations.release');
        Route::post('supplier-payments/{supplier_payment}/approve', [Payments::class, 'approve'])->middleware('idempotent')->name('payments.approve');
        Route::post('supplier-payments/{supplier_payment}/cancel', [Payments::class, 'cancel'])->name('payments.cancel');
        Route::post('supplier-payments/{supplier_payment}/post', [Payments::class, 'post'])->middleware('idempotent')->name('payments.post');
        Route::post('supplier-payments/{supplier_payment}/reverse', [Payments::class, 'reverse'])->middleware('idempotent')->name('payments.reverse');
        Route::post('supplier-payments/{supplier_payment}/cheque/deposit', [Payments::class, 'depositCheque'])->name('payments.cheque.deposit');
        Route::post('supplier-payments/{supplier_payment}/cheque/clear', [Payments::class, 'clearCheque'])->middleware('idempotent')->name('payments.cheque.clear');
        Route::post('supplier-payments/{supplier_payment}/cheque/bounce', [Payments::class, 'bounceCheque'])->middleware('idempotent')->name('payments.cheque.bounce');
        Route::post('supplier-payments/{supplier_payment}/cheque/cancel', [Payments::class, 'cancelCheque'])->name('payments.cheque.cancel');

        Route::get('supplier-credit-notes', [Notes::class, 'index'])->name('credit-notes.index');
        Route::post('supplier-credit-notes', [Notes::class, 'store'])->middleware('idempotent')->name('credit-notes.store');
        Route::get('supplier-credit-notes/{supplier_credit_note}', [Notes::class, 'show'])->name('credit-notes.show');
        Route::put('supplier-credit-notes/{supplier_credit_note}', [Notes::class, 'update'])->name('credit-notes.update');
        Route::get('supplier-credit-notes/{supplier_credit_note}/approvals', [Notes::class, 'approvals'])->name('credit-notes.approvals');
        Route::get('supplier-credit-notes/{supplier_credit_note}/history', [Notes::class, 'history'])->name('credit-notes.history');
        Route::post('supplier-credit-notes/{supplier_credit_note}/submit', [Notes::class, 'submit'])->name('credit-notes.submit');
        Route::post('supplier-credit-notes/{supplier_credit_note}/approve', [Notes::class, 'approve'])->middleware('idempotent')->name('credit-notes.approve');
        Route::post('supplier-credit-notes/{supplier_credit_note}/reject', [Notes::class, 'reject'])->name('credit-notes.reject');
        Route::post('supplier-credit-notes/{supplier_credit_note}/cancel', [Notes::class, 'cancel'])->name('credit-notes.cancel');
        Route::post('supplier-credit-notes/{supplier_credit_note}/post', [Notes::class, 'post'])->middleware('idempotent')->name('credit-notes.post');
        Route::post('supplier-credit-notes/{supplier_credit_note}/reverse', [Notes::class, 'reverse'])->middleware('idempotent')->name('credit-notes.reverse');
    });
    Route::prefix('reports')->middleware('can:'.P::REPORTS_VIEW)->name('reports.')->group(function (): void {
        Route::get('dashboard', [Reports::class, 'dashboard'])->name('dashboard');
        Route::get('purchase-orders', [Reports::class, 'orders'])->name('orders');
        Route::get('outstanding-orders', [Reports::class, 'outstandingOrders'])->name('outstanding-orders');
        Route::get('goods-received', [Reports::class, 'receipts'])->name('receipts');
        Route::get('pending-invoices', [Reports::class, 'pendingInvoices'])->name('pending-invoices');
        Route::get('supplier-invoices', [Reports::class, 'invoices'])->name('invoices');
        Route::get('overdue-invoices', [Reports::class, 'overdueInvoices'])->name('overdue-invoices');
        Route::get('payables-ageing', [Reports::class, 'ageing'])->name('ageing');
        Route::get('supplier-payments', [Reports::class, 'payments'])->name('payments');
        Route::get('cheques', [Reports::class, 'cheques'])->name('cheques');
        Route::get('payables-by-supplier', [Reports::class, 'payablesBySupplier'])->name('payables-by-supplier');
        Route::get('supplier-purchases', [Reports::class, 'supplierPurchases'])->name('supplier-purchases');
        Route::get('price-variances', [Reports::class, 'priceVariances'])->name('price-variances');
        Route::get('rejected-goods', [Reports::class, 'rejectedGoods'])->name('rejected-goods');
        Route::get('credit-notes', [Reports::class, 'creditNotes'])->name('credit-notes');
        Route::get('monthly-purchases', [Reports::class, 'monthlyPurchases'])->name('monthly-purchases');
    });
});
