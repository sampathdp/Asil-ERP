<?php

namespace Tests\Feature\Audit;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    #[Test]
    public function audit_logs_are_listed_with_filters_for_authorised_users(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $this->actingAs($admin);
        app(AuditLogger::class)->record('branch.created', 'organization', metadata: ['note' => 'a']);
        app(AuditLogger::class)->record('user.created', 'identity');

        $this->getJson('/api/v1/audit-logs?filter[module]=identity')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'user.created')
            ->assertJsonPath('data.0.actor.id', $admin->ulid);

        $this->getJson('/api/v1/audit-logs?filter[from]=not-a-date')->assertStatus(422);
    }

    #[Test]
    public function audit_logs_require_the_audit_permission(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Cashier))->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    #[Test]
    public function audit_records_carry_request_context_and_redact_secrets(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $log = app(AuditLogger::class)->record('test.event', 'test', null, [], ['password' => 'hunter2', 'name' => 'x']);

        $this->assertSame('[REDACTED]', $log->new_values['password']);
        $this->assertNotNull($log->correlation_id);
    }

    #[Test]
    public function the_model_refuses_to_modify_audit_records(): void
    {
        $log = app(AuditLogger::class)->record('test.event', 'test');

        $this->expectException(LogicException::class);
        $log->update(['event' => 'tampered']);
    }

    #[Test]
    public function the_database_refuses_raw_updates_and_deletes(): void
    {
        $log = app(AuditLogger::class)->record('test.event', 'test');

        try {
            DB::table('audit_logs')->where('id', $log->id)->update(['event' => 'tampered']);
            $this->fail('Raw update of an audit log should be rejected by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            DB::table('audit_logs')->where('id', $log->id)->delete();
            $this->fail('Raw delete of an audit log should be rejected by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertSame('test.event', AuditLog::query()->findOrFail($log->id)->event);
    }
}
