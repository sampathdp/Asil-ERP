<?php

use Illuminate\Support\Facades\Schedule;

// Run with a single cron entry: * * * * * php /path/to/backend/artisan schedule:run
Schedule::command('model:prune')->daily()->onOneServer();               // expired idempotency keys
Schedule::command('auth:clear-resets')->everyFifteenMinutes();           // expired password reset tokens
Schedule::command('sanctum:prune-expired --hours=24')->daily();          // expired API tokens
Schedule::command('queue:prune-failed --hours=720')->weekly();           // failed jobs older than 30 days
Schedule::command('erp:inventory-reconcile')->dailyAt('02:30')->onOneServer(); // stock balances vs ledger (read-only)
