<?php

namespace App\Modules\Organization\Settings;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrganizationSetting;
use Illuminate\Support\Facades\DB;

/**
 * Typed read/write access to organization settings, falling back to each
 * key's default when no row has been stored.
 */
final class OrganizationSettings
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function get(Organization $organization, OrganizationSettingKey $key): bool|int|string
    {
        $stored = OrganizationSetting::query()
            ->where('organization_id', $organization->id)
            ->where('key', $key->value)
            ->value('value');

        return $stored === null ? $key->default() : $this->coerce($key, $stored);
    }

    /**
     * @return array<string, bool|int|string>
     */
    public function all(Organization $organization): array
    {
        $stored = OrganizationSetting::query()
            ->where('organization_id', $organization->id)
            ->pluck('value', 'key');

        $values = [];
        foreach (OrganizationSettingKey::cases() as $key) {
            $values[$key->value] = $stored->has($key->value)
                ? $this->coerce($key, $stored->get($key->value))
                : $key->default();
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values  validated key => value
     */
    public function update(Organization $organization, array $values, int $actorId): void
    {
        DB::transaction(function () use ($organization, $values, $actorId): void {
            $before = $this->all($organization);
            $changed = [];

            foreach ($values as $rawKey => $value) {
                $key = OrganizationSettingKey::from($rawKey);
                $value = $this->coerce($key, $value);

                if ($before[$key->value] === $value) {
                    continue;
                }

                OrganizationSetting::query()->updateOrCreate(
                    ['organization_id' => $organization->id, 'key' => $key->value],
                    ['value' => $value, 'updated_by' => $actorId],
                );
                $changed[$key->value] = $value;
            }

            if ($changed !== []) {
                $this->audit->record(
                    'organization.settings_updated',
                    'organization',
                    $organization,
                    array_intersect_key($before, $changed),
                    $changed,
                );
            }
        });
    }

    private function coerce(OrganizationSettingKey $key, mixed $value): bool|int|string
    {
        return match ($key->type()) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            default => (string) $value,
        };
    }
}
