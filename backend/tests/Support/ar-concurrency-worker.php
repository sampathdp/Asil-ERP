<?php

/**
 * Worker used by ReceivablesConcurrencyTest. Boots the application, waits for the
 * start time so every worker hits MySQL together, then runs one action.
 *
 * Usage: php ar-concurrency-worker.php <start_at> <task> <user_id> <argument>
 *   post_invoice <ulid>            post an issued sales invoice to receivables
 *   verify <payment>               verify a submitted payment
 *   allocate <payment>|<invoice>|<amount>
 *   clear <cheque>                 record cheque clearance
 *   dishonour <cheque>             record cheque dishonour
 *   post_credit <note>             post a credit note
 *   approve_adjustment <ulid>
 *   reverse_payment <payment>
 */

use App\Modules\AccountsReceivable\Actions\ManageCustomerAdjustments;
use App\Modules\AccountsReceivable\Actions\ManageCustomerPayments;
use App\Modules\AccountsReceivable\Actions\PostReceivables;
use App\Modules\AccountsReceivable\Models\CustomerAdjustment;
use App\Modules\AccountsReceivable\Models\CustomerCheque;
use App\Modules\AccountsReceivable\Models\CustomerPayment;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\Identity\Models\User;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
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

$today = Carbon::now('Asia/Colombo')->toDateString();

try {
    switch ($task) {
        case 'post_invoice':
            $app->make(PostReceivables::class)->postInvoice($user, SalesInvoice::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'verify':
            $app->make(ManageCustomerPayments::class)->verify($user, CustomerPayment::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'allocate':
            [$payment, $invoice, $amount] = explode('|', $argument);
            $app->make(ManageCustomerPayments::class)->allocate($user, CustomerPayment::query()->where('ulid', $payment)->firstOrFail(), [['invoice_id' => $invoice, 'amount' => $amount]]);
            break;
        case 'clear':
            $app->make(ManageCustomerPayments::class)->clearCheque($user, CustomerCheque::query()->where('ulid', $argument)->firstOrFail(), $today);
            break;
        case 'dishonour':
            $app->make(ManageCustomerPayments::class)->dishonourCheque($user, CustomerCheque::query()->where('ulid', $argument)->firstOrFail(), 'Refer to drawer', $today);
            break;
        case 'post_credit':
            $app->make(PostReceivables::class)->postCreditNote($user, CustomerCreditNote::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'approve_adjustment':
            $app->make(ManageCustomerAdjustments::class)->approve($user, CustomerAdjustment::query()->where('ulid', $argument)->firstOrFail());
            break;
        case 'reverse_payment':
            $app->make(ManageCustomerPayments::class)->reverse($user, CustomerPayment::query()->where('ulid', $argument)->firstOrFail(), 'Reversal race');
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
