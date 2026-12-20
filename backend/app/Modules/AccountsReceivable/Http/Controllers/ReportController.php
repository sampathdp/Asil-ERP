<?php

namespace App\Modules\AccountsReceivable\Http\Controllers;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as P;
use App\Modules\AccountsReceivable\Services\ReceivableReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends ArController
{
    /** Names of the available receivable reports. */
    public function index(Request $request, ReceivableReports $reports): JsonResponse
    {
        $this->allow($request, P::REPORTS_VIEW);

        return $this->ok($reports->names());
    }

    /**
     * Run a report. Filters: date_from, date_to, as_of, customer_id, representative_id, method.
     */
    public function show(Request $request, string $report, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::REPORTS_VIEW);
        $filters = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'], 'as_of' => ['nullable', 'date_format:Y-m-d'],
            'customer_id' => ['nullable', 'string', 'size:26'], 'representative_id' => ['nullable', 'string', 'size:26'],
            'method' => ['nullable', 'in:cash,bank_transfer,cheque,other'],
        ]);

        return $this->ok($reports->run($user, $report, $filters));
    }
}
