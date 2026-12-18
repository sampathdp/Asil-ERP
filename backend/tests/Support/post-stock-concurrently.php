<?php

/**
 * Worker used by InventoryConcurrencyTest. Boots the application, waits until
 * the given start time (so every worker hits the database together), performs
 * one stock posting and prints the outcome as JSON.
 *
 * Usage: php post-stock-concurrently.php <start_at_unix_float> <action> <document_id> <user_id>
 *   action: approve-adjustment | post-opening-stock | dispatch-transfer
 */

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\Actions\PostOpeningStock;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $action, $documentId, $userId] = $argv;

$user = User::query()->findOrFail((int) $userId);
Auth::guard()->setUser($user);

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    match ($action) {
        'approve-adjustment' => $app->make(ManageStockAdjustments::class)
            ->approve($user, StockAdjustment::query()->findOrFail((int) $documentId)),
        'post-opening-stock' => $app->make(PostOpeningStock::class)
            ->post($user, OpeningStockBatch::query()->findOrFail((int) $documentId)),
        'dispatch-transfer' => $app->make(ManageStockTransfers::class)
            ->dispatch($user, StockTransfer::query()->findOrFail((int) $documentId)),
    };
    echo json_encode(['ok' => true, 'code' => null]);
} catch (BusinessRuleViolation $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    // Anything else (deadlock after retries, lock timeout, bug) is reported as-is.
    echo json_encode(['ok' => false, 'code' => $e::class, 'message' => $e->getMessage()]);
}
