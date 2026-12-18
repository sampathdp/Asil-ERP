<?php

namespace App\Modules\Identity\Console;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Creates the first owner account in a fresh environment (production included).
 * The password is typed interactively and never appears in shell history.
 */
class CreateSuperAdminCommand extends Command
{
    protected $signature = 'erp:create-super-admin {--email=} {--name=}';

    protected $description = 'Create a Super Admin (owner) account';

    public function handle(AuditLogger $audit): int
    {
        $organization = Organization::query()->where('code', config('erp.seed.organization_code'))->first();
        if ($organization === null) {
            $this->error('Organization not found. Run "php artisan db:seed --class=FoundationSeeder" first.');

            return self::FAILURE;
        }

        $email = mb_strtolower((string) ($this->option('email') ?: text('Email', required: true)));
        $name = (string) ($this->option('name') ?: text('Full name', required: true));
        $secret = password('Password (min 12 chars, upper, lower, digit)', required: true);
        $confirm = password('Confirm password', required: true);

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $secret, 'password_confirmation' => $confirm],
            [
                'email' => ['required', 'email:rfc', 'max:191', 'unique:users,email'],
                'name' => ['required', 'string', 'max:150'],
                'password' => ['required', 'confirmed', Password::defaults()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($organization, $email, $name, $secret, $audit): void {
            $user = new User(['name' => $name, 'email' => $email]);
            $user->forceFill([
                'organization_id' => $organization->id,
                'password' => $secret,
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ])->save();
            $user->syncRoles([SystemRole::SuperAdmin->value]);

            $audit->record('user.created', 'identity', $user, [], [
                'email' => $email, 'roles' => [SystemRole::SuperAdmin->value],
            ], ['source' => 'console']);
        });

        $this->info("Super Admin {$email} created.");

        return self::SUCCESS;
    }
}
