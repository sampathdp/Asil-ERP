<?php

namespace App\Modules\AccessControl\Console;

use App\Modules\AccessControl\Services\PermissionSynchronizer;
use Illuminate\Console\Command;

class SyncPermissionsCommand extends Command
{
    protected $signature = 'erp:sync-permissions {--remove-stale : Delete permissions that are no longer declared in code}';

    protected $description = 'Synchronise the permissions table with the permissions declared by the application modules';

    public function handle(PermissionSynchronizer $synchronizer): int
    {
        $result = $synchronizer->sync((bool) $this->option('remove-stale'));

        $this->info(sprintf('Permissions created: %d, removed: %d', count($result['created']), count($result['removed'])));
        foreach ($result['created'] as $name) {
            $this->line("  + {$name}");
        }
        foreach ($result['removed'] as $name) {
            $this->line("  - {$name}");
        }

        return self::SUCCESS;
    }
}
