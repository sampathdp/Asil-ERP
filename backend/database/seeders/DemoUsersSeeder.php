<?php

namespace Database\Seeders;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LOCAL DEVELOPMENT ONLY: one user per system role (<role>@autodiag.local).
 *
 * The password comes from SEED_DEMO_PASSWORD; if it is empty a random one is
 * generated and printed once. Refuses to run outside local/testing.
 */
class DemoUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoUsersSeeder may only run in local or testing environments.');
        }

        $password = (string) config('erp.seed.demo_password');
        $generated = false;
        if ($password === '') {
            $password = 'Ads-'.Str::password(16, symbols: false).'9a';
            $generated = true;
        }

        $organization = Organization::query()->where('code', config('erp.seed.organization_code'))->firstOrFail();
        $headOffice = Branch::query()->where('organization_id', $organization->id)->where('code', 'HO')->first();

        foreach (SystemRole::cases() as $role) {
            $email = str_replace('_', '.', $role->value).'@autodiag.local';

            $user = User::query()->firstOrNew(['email' => $email]);
            if ($user->exists) {
                continue;
            }

            $user->fill(['name' => 'Demo '.$role->displayName()]);
            $user->forceFill([
                'organization_id' => $organization->id,
                'branch_id' => $headOffice?->id,
                'password' => $password,
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'email_verified_at' => now(),
            ])->save();
            $user->syncRoles([$role->value]);

            $this->command?->line("  demo user: {$email}");
        }

        if ($generated) {
            $this->command?->warn("Generated demo password (shown once): {$password}");
        }
    }
}
