<?php

namespace App\Modules\Identity\Data;

/**
 * Validated input for creating / updating a user.
 */
final readonly class UserData
{
    /**
     * @param  list<string>|null  $roleIds  public role ids; null = leave roles unchanged
     */
    public function __construct(
        public string $name,
        public string $email,
        public ?string $phone,
        public ?string $branchId,
        public ?array $roleIds,
        public ?string $password = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        return new self(
            name: trim((string) $validated['name']),
            email: mb_strtolower(trim((string) $validated['email'])),
            phone: $validated['phone'] ?? null,
            branchId: $validated['branch_id'] ?? null,
            roleIds: array_key_exists('role_ids', $validated) ? array_values($validated['role_ids']) : null,
            password: $validated['password'] ?? null,
        );
    }
}
