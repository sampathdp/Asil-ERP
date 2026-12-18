<?php

namespace App\Modules\Shared\Authorization;

use InvalidArgumentException;

/**
 * Code-level catalogue of every permission the application understands. Each
 * module registers its own permissions from its service provider; the
 * AccessControl module synchronises this catalogue to the database
 * (php artisan erp:sync-permissions). Keeping the catalogue in code means a
 * permission check can never reference a permission that does not exist.
 */
final class PermissionRegistry
{
    /** @var array<string, PermissionDefinition> */
    private array $definitions = [];

    /**
     * @param  iterable<PermissionDefinition>  $definitions
     */
    public function register(iterable $definitions): void
    {
        foreach ($definitions as $definition) {
            if (preg_match('/^[a-z_]+\.[a-z_]+$/', $definition->name) !== 1) {
                throw new InvalidArgumentException("Invalid permission name [{$definition->name}].");
            }

            $this->definitions[$definition->name] = $definition;
        }
    }

    /**
     * @return array<string, PermissionDefinition>
     */
    public function all(): array
    {
        $definitions = $this->definitions;
        ksort($definitions);

        return $definitions;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    public function has(string $name): bool
    {
        return isset($this->definitions[$name]);
    }

    public function get(string $name): ?PermissionDefinition
    {
        return $this->definitions[$name] ?? null;
    }
}
