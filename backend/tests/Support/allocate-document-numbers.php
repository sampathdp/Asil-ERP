<?php

/**
 * Worker used by DocumentNumberConcurrencyTest. Boots the application and
 * allocates N numbers, each in its own transaction (like N documents being
 * saved), then prints them as JSON.
 *
 * Usage: php allocate-document-numbers.php <organization_id> <document_type> <count>
 */

use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $organizationId, $type, $count] = $argv;

$organization = Organization::query()->findOrFail((int) $organizationId);
$generator = $app->make(DocumentNumberGenerator::class);
$numbers = [];

for ($i = 0; $i < (int) $count; $i++) {
    $numbers[] = DB::transaction(
        fn () => $generator->next($organization, DocumentType::from($type)),
        attempts: 5, // retry on deadlock, as production code should
    );
}

echo json_encode($numbers);
