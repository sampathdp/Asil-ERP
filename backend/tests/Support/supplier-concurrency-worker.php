<?php

/**
 * Worker used by SupplierConcurrencyTest. Boots the application, waits until
 * the given start time so every worker hits MySQL together, and runs one task.
 *
 * Usage:
 *   php supplier-concurrency-worker.php <start_at_unix_float> register <user_id> <count>
 *       registers <count> suppliers through the real SaveSupplier action, prints their codes
 *   php supplier-concurrency-worker.php <start_at_unix_float> primary <user_id> <contact_id>
 *       makes the contact the primary one, prints the outcome
 */

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Actions\ManageSupplierContacts;
use App\Modules\Suppliers\Actions\SaveSupplier;
use App\Modules\Suppliers\Data\SupplierData;
use App\Modules\Suppliers\Models\SupplierContact;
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
    if ($task === 'register') {
        $codes = [];
        for ($i = 0; $i < (int) $argument; $i++) {
            $supplier = $app->make(SaveSupplier::class)->create($user, SupplierData::fromValidated([
                'name' => 'Concurrent '.uniqid(),
                'supplier_type' => 'foreign',
                'country_code' => 'CN',
            ]));
            $codes[] = $supplier->code;
        }
        echo json_encode(['ok' => true, 'codes' => $codes]);
    } else {
        $contact = SupplierContact::query()->findOrFail((int) $argument);
        $app->make(ManageSupplierContacts::class)->setPrimary($contact);
        echo json_encode(['ok' => true]);
    }
} catch (BusinessRuleViolation $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => $e::class, 'message' => $e->getMessage()]);
}
