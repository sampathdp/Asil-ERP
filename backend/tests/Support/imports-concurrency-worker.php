<?php

/**
 * Worker used by ImportsConcurrencyTest. Boots the application, waits for the
 * start time so every worker hits MySQL together, then runs one action.
 *
 * Usage: php imports-concurrency-worker.php <start_at> <task> <user_id> <argument>
 *   landed-post <shipment:calculation>  post an approved landed-cost calculation (ULIDs)
 *   grn-link <shipment:note>            link a goods received note to a shipment (ULIDs)
 *   shipment-create <base64>            create a shipment from base64(JSON payload)
 */

use App\Modules\Identity\Models\User;
use App\Modules\Imports\Actions\ManageLandedCosts;
use App\Modules\Imports\Actions\ManageShipments;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Models\Warehouse;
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
        case 'landed-post':
            [$shipment, $calculation] = explode(':', $argument);
            $app->make(ManageLandedCosts::class)->post($user, ImportLandedCostCalculation::query()->where('ulid', $calculation)->firstOrFail());
            break;
        case 'grn-link':
            [$shipment, $note] = explode(':', $argument);
            $app->make(ManageShipments::class)->linkReceipt($user, ImportShipment::query()->where('ulid', $shipment)->firstOrFail(), GoodsReceivedNote::query()->where('ulid', $note)->firstOrFail());
            break;
        case 'shipment-create':
            $data = json_decode(base64_decode($argument), true, flags: JSON_THROW_ON_ERROR);
            $app->make(ManageShipments::class)->create(
                $user,
                Supplier::query()->where('ulid', $data['supplier_id'])->firstOrFail(),
                Warehouse::query()->where('ulid', $data['destination_warehouse_id'])->firstOrFail(),
                $data,
            );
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
