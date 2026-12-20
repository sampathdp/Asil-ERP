<?php

/**
 * Worker used by PurchasingConcurrencyTest. Boots the application, waits for
 * the start time so every worker hits MySQL together, then runs one action.
 *
 * Usage: php purchasing-concurrency-worker.php <start_at> <task> <user_id> <argument>
 *   grn-post <ulid>          post a goods received note
 *   invoice-post <ulid>      post a supplier invoice
 *   invoice-create <base64>  create a supplier invoice from base64(JSON payload)
 *   payment-create <base64>  create a supplier payment (with allocations) from base64(JSON payload)
 *   payment-post <ulid>      post a supplier payment
 */

use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\Actions\ManageGoodsReceipts;
use App\Modules\Purchasing\Actions\ManageSupplierInvoices;
use App\Modules\Purchasing\Actions\ManageSupplierPayments;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $task, $userId, $argument] = $argv;

$user = User::query()->findOrFail((int) $userId);
Auth::guard()->setUser($user);

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    switch ($task) {
        case 'grn-post':
            $app->make(ManageGoodsReceipts::class)->post($user, GoodsReceivedNote::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'invoice-post':
            $app->make(ManageSupplierInvoices::class)->post($user, SupplierInvoice::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'invoice-create':
            $app->make(ManageSupplierInvoices::class)->create($user, json_decode(base64_decode($argument), true, flags: JSON_THROW_ON_ERROR));
            break;
        case 'payment-create':
            $app->make(ManageSupplierPayments::class)->create($user, json_decode(base64_decode($argument), true, flags: JSON_THROW_ON_ERROR));
            break;
        case 'payment-post':
            $app->make(ManageSupplierPayments::class)->post($user, SupplierPayment::query()->where('ulid', $argument)->firstOrFail());
            break;
        default:
            throw new InvalidArgumentException("Unknown task {$task}");
    }
    echo json_encode(['ok' => true]);
} catch (BusinessRuleViolation $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => $e::class, 'message' => $e->getMessage()]);
}
