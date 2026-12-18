<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Actions\PostOpeningStock;
use App\Modules\Inventory\Http\Resources\OpeningStockReviewResource;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Warehouses\Http\Resources\OpeningStockBatchResource;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OpeningStockPostingController extends Controller
{
    private const DETAIL = [
        'warehouse', 'preparer:id,ulid,name', 'submitter:id,ulid,name', 'poster:id,ulid,name', 'reverser:id,ulid,name',
        'lines.product.unit', 'lines.location',
    ];

    /**
     * Pre-posting review: totals and every problem that would stop posting.
     */
    public function review(OpeningStockBatch $openingStockBatch, PostOpeningStock $action): OpeningStockReviewResource
    {
        Gate::authorize('postOpeningStock', $openingStockBatch);

        $review = $action->review($openingStockBatch);

        return OpeningStockReviewResource::make([
            ...$review,
            'currency' => (string) Organization::query()->whereKey($openingStockBatch->organization_id)->value('base_currency'),
        ]);
    }

    /**
     * Post a submitted batch to the stock ledger (final; corrections by reversal).
     */
    public function post(Request $request, OpeningStockBatch $openingStockBatch, PostOpeningStock $action): OpeningStockBatchResource
    {
        Gate::authorize('postOpeningStock', $openingStockBatch);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $batch = $action->post($user, $openingStockBatch);

        return OpeningStockBatchResource::make($batch->load(self::DETAIL)->loadCount('lines'))->withMessage('Opening stock posted.');
    }

    /**
     * Reverse a posted batch (reason required). Needs the stock to still be there.
     */
    public function reverse(ReasonRequest $request, OpeningStockBatch $openingStockBatch, PostOpeningStock $action): OpeningStockBatchResource
    {
        Gate::authorize('reverseOpeningStock', $openingStockBatch);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $batch = $action->reverse($user, $openingStockBatch, $request->reason());

        return OpeningStockBatchResource::make($batch->load(self::DETAIL)->loadCount('lines'))->withMessage('Opening stock reversed.');
    }
}
