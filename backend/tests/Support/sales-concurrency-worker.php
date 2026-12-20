<?php

/**
 * Worker used by SalesConcurrencyTest. Boots the application, waits for the
 * start time so every worker hits MySQL together, then runs one action.
 *
 * Usage: php sales-concurrency-worker.php <start_at> <task> <user_id> <argument>
 *   reserve <ulid>   reserve stock for a sales order
 *   post_dispatch <ulid>   post a draft dispatch
 *   invoice <order>|<dispatchLine>|<qty>   create an invoice
 *   create_return <invoice>|<invoiceLine>|<qty>|<reason>   request a customer return
 *   dispose_return <ulid>   post an inspected return to stock
 */

use App\Modules\CustomerReturns\Actions\ManageCustomerReturns;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Identity\Models\User;
use App\Modules\Sales\Actions\ManageSalesDispatches;
use App\Modules\Sales\Actions\ManageSalesInvoices;
use App\Modules\Sales\Actions\ManageSalesOrders;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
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
        case 'reserve':
            $app->make(ManageSalesOrders::class)->reserve($user, SalesOrder::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'post_dispatch':
            $app->make(ManageSalesDispatches::class)->post($user, SalesDispatch::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'invoice': // argument: orderUlid|dispatchLineUlid|quantity
            [$orderUlid, $lineUlid, $qty] = explode('|', $argument);
            $app->make(ManageSalesInvoices::class)->create($user, SalesOrder::query()->where('ulid', $orderUlid)->firstOrFail(), ['invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $lineUlid, 'quantity' => $qty]]]);
            break;
        case 'create_return': // argument: invoiceUlid|invoiceLineUlid|quantity|reasonUlid
            [$invoiceUlid, $lineUlid, $qty, $reasonUlid] = explode('|', $argument);
            $app->make(ManageCustomerReturns::class)->create($user, SalesInvoice::query()->where('ulid', $invoiceUlid)->firstOrFail(), ['return_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['invoice_line_id' => $lineUlid, 'quantity' => $qty, 'reason_id' => $reasonUlid]]]);
            break;
        case 'dispose_return':
            $app->make(ManageCustomerReturns::class)->dispose($user, CustomerReturn::query()->where('ulid', $argument)->firstOrFail());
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
