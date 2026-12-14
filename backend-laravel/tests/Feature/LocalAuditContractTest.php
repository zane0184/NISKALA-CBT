<?php

namespace Tests\Feature;

use App\Data\Audit\AuditActor;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditPayloadSanitizer;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class LocalAuditContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_service_keeps_local_actor_and_sanitizes_legacy_tenant_metadata(): void
    {
        [, $user] = $this->createLegacyTenantAndUser();

        app(AuditService::class)->log(
            'LOCAL_AUDIT_TEST',
            'LocalEntity',
            'local-entity-1',
            ['tenant_id' => 'legacy-tenant', 'tenant_code' => 'LEGACY', 'status' => 'OLD'],
            ['tenant_id' => 'legacy-tenant', 'tenant_context' => ['tenant_id' => 'nested-legacy'], 'status' => 'NEW']
        );

        $event = AuditLog::query()->where('action', 'LOCAL_AUDIT_TEST')->sole();

        $this->assertDatabaseHas('audit_logs', [
            'id' => $event->id,
            'user_id' => auth()->id(),
            'action' => 'LOCAL_AUDIT_TEST',
        ]);
        $this->assertArrayNotHasKey('tenant_id', $event->old_values ?? []);
        $this->assertArrayNotHasKey('tenant_code', $event->old_values ?? []);
        $this->assertArrayNotHasKey('tenant_id', $event->new_values ?? []);
        $this->assertArrayNotHasKey('tenant_context', $event->new_values ?? []);
        $this->assertSame('NEW', $event->new_values['status'] ?? null);
        $this->assertSame('USER', $event->actor_type);
        $this->assertSame($user->name, $event->actor_name_snapshot);
    }

    public function test_audit_service_supports_system_event_without_authenticated_user(): void
    {
        auth()->logout();

        app(AuditService::class)->log(
            'LOCAL_SYSTEM_EVENT',
            'SystemProcess',
            'scheduler-1',
            null,
            ['result' => 'completed'],
            AuditActor::system('TestScheduler')
        );

        $event = AuditLog::query()->where('action', 'LOCAL_SYSTEM_EVENT')->sole();

        $this->assertNull($event->user_id);
        $this->assertSame('SystemProcess', $event->entity_type);
        $this->assertSame(['result' => 'completed'], $event->new_values);
        $this->assertSame('SYSTEM', $event->actor_type);
        $this->assertSame('TestScheduler', $event->actor_name_snapshot);
    }

    public function test_audit_payload_sanitizer_removes_legacy_tenant_id_recursively(): void
    {
        $sanitized = app(AuditPayloadSanitizer::class)->sanitize([
            'tenant_id' => 'legacy-root',
            'nested' => [
                'tenant_id' => 'legacy-child',
                'status' => 'ACTIVE',
            ],
        ]);

        $this->assertArrayNotHasKey('tenant_id', $sanitized);
        $this->assertArrayNotHasKey('tenant_id', $sanitized['nested']);
        $this->assertSame('ACTIVE', $sanitized['nested']['status']);
    }


    public function test_audit_service_rejects_anonymous_event_without_explicit_system_actor(): void
    {
        auth()->logout();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An explicit SYSTEM or INSTALLER actor is required');

        app(AuditService::class)->log(
            'ANONYMOUS_EVENT',
            'SystemProcess',
            'anonymous-1'
        );
    }

    public function test_installer_actor_snapshot_can_retain_verified_initiator_reference(): void
    {
        [, $user] = $this->createLegacyTenantAndUser();

        app(AuditService::class)->log(
            'INSTALLER_CONTRACT_TEST',
            'installation',
            'installation-1',
            null,
            ['state' => 'LOCKED'],
            AuditActor::installer('CBT Installer', $user)
        );

        $event = AuditLog::query()->where('action', 'INSTALLER_CONTRACT_TEST')->sole();

        $this->assertSame('INSTALLER', $event->actor_type);
        $this->assertSame('CBT Installer', $event->actor_name_snapshot);
        $this->assertSame((string) $user->id, (string) $event->user_id);
    }

    public function test_actor_snapshot_survives_user_deletion(): void
    {
        [, $user] = $this->createLegacyTenantAndUser();
        $actorName = $user->name;

        app(AuditService::class)->log(
            'USER_SNAPSHOT_DELETE_TEST',
            'User',
            (string) $user->id
        );

        $event = AuditLog::query()->where('action', 'USER_SNAPSHOT_DELETE_TEST')->sole();
        $user->delete();
        $event->refresh();

        $this->assertNull($event->user_id);
        $this->assertSame('USER', $event->actor_type);
        $this->assertSame($actorName, $event->actor_name_snapshot);
    }

    private function createLegacyTenantAndUser(): array
    {
        $tenant = Tenant::create([
            'name' => 'Audit Contract School',
            'code' => 'AUDIT-CONTRACT',
            'nsm' => '123456789012',
            'npsn' => '12345678',
            'status' => 'ACTIVE',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->actingAs($user);

        return [$tenant, $user];
    }
}
