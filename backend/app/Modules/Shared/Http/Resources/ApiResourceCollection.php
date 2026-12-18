<?php

namespace App\Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Collection envelope: { success: true, data: [...], meta: { pagination } }.
 * Paginated collections expose only the numbers clients need (no URLs that
 * leak internal hosts behind proxies).
 */
class ApiResourceCollection extends AnonymousResourceCollection
{
    /**
     * @return array<string, mixed>
     */
    public function with(Request $request): array
    {
        return ['success' => true];
    }

    /**
     * @param  array<string, mixed>  $paginated
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        return [
            'meta' => [
                'pagination' => [
                    'current_page' => $paginated['current_page'],
                    'per_page' => $paginated['per_page'],
                    'total' => $paginated['total'] ?? null,
                    'last_page' => $paginated['last_page'] ?? null,
                    'from' => $paginated['from'],
                    'to' => $paginated['to'],
                ],
            ],
        ];
    }
}
