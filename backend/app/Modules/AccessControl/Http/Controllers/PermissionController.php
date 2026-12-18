<?php

namespace App\Modules\AccessControl\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Authorization\PermissionDefinition;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    /**
     * The permission catalogue grouped by module (for the role editor).
     */
    public function index(PermissionRegistry $registry): JsonResponse
    {
        $groups = collect($registry->all())
            ->groupBy(fn (PermissionDefinition $definition) => $definition->module)
            ->map(fn ($definitions, string $module) => [
                'module' => $module,
                'permissions' => $definitions->map(fn (PermissionDefinition $definition) => [
                    'name' => $definition->name,
                    'label' => $definition->label,
                    'description' => $definition->description,
                ])->values(),
            ])
            ->sortKeys()
            ->values();

        return ApiResponse::message('Permissions loaded.', ['groups' => $groups->all()]);
    }
}
