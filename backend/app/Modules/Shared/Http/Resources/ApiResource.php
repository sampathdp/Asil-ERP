<?php

namespace App\Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Base resource for every API payload. Adds the standard envelope:
 * { success: true, message?: string, data: {...} }.
 */
abstract class ApiResource extends JsonResource
{
    protected ?string $message = null;

    public function withMessage(string $message): static
    {
        $this->message = $message;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(Request $request): array
    {
        return array_filter([
            'success' => true,
            'message' => $this->message,
        ], fn ($value) => $value !== null);
    }

    /**
     * Collections get the same envelope (see ApiResourceCollection).
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): ApiResourceCollection
    {
        return new ApiResourceCollection($resource, static::class);
    }
}
