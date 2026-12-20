<?php

/**
 * Deploy endpoint for shared hosting without SSH. Called only by the CI deploy workflow.
 *
 * Security model:
 *  - Off (404) unless OPS_TOKEN (>= 40 chars) is set in the server .env.
 *  - HTTPS only, POST only, token in the X-Ops-Token header only (never the URL or body).
 *  - Constant-time token comparison, per-IP lockout after repeated failures, optional IP allow-list.
 *  - Fixed list of actions; no arbitrary artisan command, no user-supplied shell, no file paths
 *    except migration files that match a strict pattern inside database/migrations.
 *  - Responses are never cached and never contain stack traces; details go to the Laravel log.
 *  - create-admin works only while the users table is empty, and the password comes from a
 *    CI secret, so nothing sensitive is printed in logs.
 *
 * Remove this file (or blank OPS_TOKEN) when the server is set up and you deploy no more.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

define('LARAVEL_START', microtime(true));

function ops_respond(int $status, array $body, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header_remove('X-Powered-By');
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Transport checks first: they need nothing from the framework.
$https = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (! $https) {
    ops_respond(403, ['error' => 'HTTPS required']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ops_respond(405, ['error' => 'POST required'], ['Allow' => 'POST']);
}

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = (string) (config('ops.token') ?: env('OPS_TOKEN', ''));
if (strlen($expected) < 40) {
    ops_respond(404, ['error' => 'Not found']); // disabled: look like a missing file
}

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$allowed = (array) config('ops.allowed_ips', []);
if ($allowed !== [] && ! in_array($ip, $allowed, true)) {
    ops_respond(403, ['error' => 'Forbidden']);
}

// --- Brute-force lockout, kept in a private file under storage/ -------------------------
$lockFile = storage_path('framework/ops-attempts.json');
$maxFailures = (int) config('ops.max_failures', 5);
$window = (int) config('ops.lockout_seconds', 900);
$now = time();

$loadAttempts = static function () use ($lockFile, $window, $now): array {
    $data = is_file($lockFile) ? json_decode((string) file_get_contents($lockFile), true) : [];
    $data = is_array($data) ? $data : [];
    foreach ($data as $key => $times) {
        $data[$key] = array_values(array_filter((array) $times, static fn ($t) => is_int($t) && $t > $now - $window));
        if ($data[$key] === []) {
            unset($data[$key]);
        }
    }

    return $data;
};
$saveAttempts = static function (array $data) use ($lockFile): void {
    @file_put_contents($lockFile, json_encode($data), LOCK_EX);
    @chmod($lockFile, 0600);
};

$attempts = $loadAttempts();
if (count($attempts[$ip] ?? []) >= $maxFailures) {
    ops_respond(429, ['error' => 'Too many failed attempts'], ['Retry-After' => (string) $window]);
}

$given = (string) ($_SERVER['HTTP_X_OPS_TOKEN'] ?? '');
if ($given === '' || ! hash_equals($expected, $given)) {
    $attempts[$ip][] = $now;
    $saveAttempts($attempts);
    Log::warning('ops.php: rejected request', ['ip' => $ip]);
    usleep(random_int(400_000, 900_000));
    ops_respond(403, ['error' => 'Forbidden']);
}

// Authenticated: clear this IP's failures.
if (isset($attempts[$ip])) {
    unset($attempts[$ip]);
    $saveAttempts($attempts);
}

// --- Actions ------------------------------------------------------------------------------
$action = (string) ($_GET['action'] ?? '');
Log::info('ops.php: action', ['action' => $action, 'ip' => $ip]);

$artisan = static function (string $command, array $args = []): string {
    $code = Artisan::call($command, $args);
    $out = trim(Artisan::output());
    if ($code !== 0) {
        throw new RuntimeException("$command exited with code $code: $out");
    }

    return $out;
};

try {
    switch ($action) {
        case 'fix-storage':
            foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'app/private'] as $dir) {
                $path = storage_path($dir);
                if (! is_dir($path) && ! mkdir($path, 0750, true) && ! is_dir($path)) {
                    throw new RuntimeException("cannot create storage/$dir");
                }
            }
            ops_respond(200, ['ok' => true]);

        case 'reset':
            $artisan('optimize:clear');
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            ops_respond(200, ['ok' => true]);

        case 'migrate':
            $raw = array_filter(array_map('trim', explode(',', (string) ($_POST['paths'] ?? ''))));
            if ($raw === [] || count($raw) > 50) {
                ops_respond(422, ['error' => 'paths: 1 to 50 migration files required']);
            }
            $applied = [];
            sort($raw, SORT_STRING); // migration file names sort chronologically
            foreach ($raw as $rel) {
                // Only database/migrations/<name>.php, no traversal, must exist.
                if (! preg_match('#^database/migrations/[A-Za-z0-9_]+\.php$#', $rel) || ! is_file(base_path($rel))) {
                    ops_respond(422, ['error' => 'invalid migration path', 'path' => substr($rel, 0, 120)]);
                }
                $artisan('migrate', ['--path' => $rel, '--force' => true]);
                $applied[] = $rel;
            }
            $artisan('erp:sync-permissions');
            ops_respond(200, ['ok' => true, 'applied' => $applied]);

        case 'migrate-all':
            $out = $artisan('migrate', ['--force' => true]);
            $artisan('erp:sync-permissions');
            ops_respond(200, ['ok' => true, 'output' => $out]);

        case 'seed':
            // Production-safe reference data only; never the demo seeders.
            foreach (['FoundationSeeder', 'RolesAndPermissionsSeeder'] as $seeder) {
                $artisan('db:seed', ['--class' => "Database\\Seeders\\$seeder", '--force' => true]);
            }
            $artisan('erp:sync-permissions');
            ops_respond(200, ['ok' => true]);

        case 'create-admin':
            $userModel = \App\Modules\Identity\Models\User::class;
            if ($userModel::query()->exists()) {
                ops_respond(409, ['error' => 'users already exist; create-admin works on an empty system only']);
            }
            $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $secret = (string) ($_POST['password'] ?? '');
            $validator = \Illuminate\Support\Facades\Validator::make(
                ['email' => $email, 'name' => $name, 'password' => $secret, 'password_confirmation' => $secret],
                [
                    'email' => ['required', 'email:rfc', 'max:191'],
                    'name' => ['required', 'string', 'max:150'],
                    'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
                ],
            );
            if ($validator->fails()) {
                ops_respond(422, ['error' => 'validation failed', 'details' => $validator->errors()->all()]);
            }
            $organization = \App\Modules\Organization\Models\Organization::query()
                ->where('code', config('erp.seed.organization_code'))->first();
            if ($organization === null) {
                ops_respond(409, ['error' => 'run the seed action first']);
            }
            \Illuminate\Support\Facades\DB::transaction(function () use ($userModel, $organization, $email, $name, $secret): void {
                $user = new $userModel(['name' => $name, 'email' => $email]);
                $user->forceFill([
                    'organization_id' => $organization->id,
                    'password' => $secret,
                    'status' => \App\Modules\Identity\Enums\UserStatus::Active,
                    'must_change_password' => true,
                    'password_changed_at' => now(),
                ])->save();
                $user->syncRoles([\App\Modules\AccessControl\Enums\SystemRole::SuperAdmin->value]);
                app(\App\Modules\Audit\Services\AuditLogger::class)->record(
                    'user.created', 'identity', $user, [],
                    ['email' => $email, 'roles' => [\App\Modules\AccessControl\Enums\SystemRole::SuperAdmin->value]],
                    ['source' => 'ops'],
                );
            });
            ops_respond(200, ['ok' => true, 'email' => $email]);

        default:
            ops_respond(400, ['error' => 'unknown action']);
    }
} catch (Throwable $e) {
    Log::error('ops.php: action failed', ['action' => $action, 'exception' => $e]);
    // The caller is authenticated, so a short reason helps CI; no trace, no file paths.
    ops_respond(500, ['error' => mb_substr($e::class.': '.$e->getMessage(), 0, 500)]);
}
