<?php

namespace App\Modules\AccessControl\Models;

use Spatie\Permission\Models\Permission as SpatiePermission;

/**
 * @property int $id
 * @property string $name
 * @property string $guard_name
 */
class Permission extends SpatiePermission {}
