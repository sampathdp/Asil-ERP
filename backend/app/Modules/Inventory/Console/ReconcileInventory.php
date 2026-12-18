<?php

namespace App\Modules\Inventory\Console;

use App\Modules\Inventory\Services\InventoryReconciler;
use App\Modules\Organization\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Compares stock balances and cost pools with the stock ledger. Exit code 1
 * (and an error log line) when anything differs. Scheduled daily.
 */
class ReconcileInventory extends Command
{
    protected $signature = 'erp:inventory-reconcile {--organization= : Organisation code (default: all)}';

    protected $description = 'Check stock balances and cost pools against the stock ledger (read-only)';

    public function handle(InventoryReconciler $reconciler): int
    {
        $organizations = Organization::query()
            ->when($this->option('organization'), fn ($query, $code) => $query->where('code', $code))
            ->get();

        $failed = false;
        foreach ($organizations as $organization) {
            $issues = $reconciler->check($organization->id);

            if ($issues === []) {
                $this->info("{$organization->code}: stock ledger, balances and cost pools agree.");

                continue;
            }

            $failed = true;
            $this->error("{$organization->code}: ".count($issues).' difference(s) found.');
            $this->table(['check', 'product_id', 'warehouse_id', 'location_id', 'expected', 'actual'], $issues);
            Log::error('Inventory reconciliation found differences.', ['organization' => $organization->code, 'issues' => $issues]);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
