<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Rombel;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StudentImportService;
use App\Services\TeacherImportService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ImportFailureAuditContractTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'user.manage', 'label' => 'Manage Users']);
        $role->permissions()->attach($permission->id);
        $this->admin->roles()->attach($role->id);

        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_rejected_student_import_attempt_is_audited_without_row_data_or_credentials(): void
    {
        $preview = [
            'total' => 2,
            'valid' => 1,
            'invalid' => 1,
            'file_sha256' => str_repeat('a', 64),
            'idempotency_key' => 'test-idempotency-key',
            'rows' => [
                [
                    'row' => 2,
                    'data' => [
                        'name' => 'Private Student Name',
                        'nisn' => '0001234567',
                        'phone' => '081234567890',
                        'password' => 'temporary-secret',
                    ],
                    'errors' => ['Invalid row'],
                ],
            ],
        ];

        try {
            app(StudentImportService::class)->import(
                $preview,
                (string) $this->tenant->id,
                (string) $this->admin->id
            );
            $this->fail('Invalid student import preview must be rejected.');
        } catch (ValidationException) {
            // Expected: the failed attempt must still be persisted after validation rejects it.
        }

        $event = AuditLog::query()
            ->where('action', 'STUDENT_IMPORT_ATTEMPT_FAILED')
            ->sole();

        $this->assertSame('StudentImportAttempt', $event->entity_type);
        $this->assertSame((string) $this->admin->id, (string) $event->user_id);
        $this->assertSameAuditPayload([
            'failure_code' => 'VALIDATION_REJECTED',
            'failure_stage' => 'PRE_IMPORT_VALIDATION',
            'file_sha256' => str_repeat('a', 64),
            'total_rows' => 2,
            'invalid_rows' => 1,
        ], $event->new_values);
        $this->assertArrayNotHasKey('rows', $event->new_values);
        $this->assertArrayNotHasKey('name', $event->new_values);
        $this->assertArrayNotHasKey('nisn', $event->new_values);
        $this->assertArrayNotHasKey('phone', $event->new_values);
        $this->assertArrayNotHasKey('password', $event->new_values);
        $this->assertDatabaseCount('student_import_batches', 0);
    }

    public function test_student_transaction_rollback_keeps_failure_event_after_batch_row_is_rolled_back(): void
    {
        $rombel = Rombel::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => 'ACTIVE',
        ]);

        $preview = [
            'total' => 1,
            'valid' => 1,
            'invalid' => 0,
            'file_sha256' => str_repeat('b', 64),
            'idempotency_key' => 'student-rollback-test',
            'rows' => [],
        ];

        try {
            app(StudentImportService::class)->import(
                $preview,
                (string) $this->tenant->id,
                (string) $this->admin->id,
                (string) $rombel->id
            );
            $this->fail('Missing SISWA role should roll back the import batch.');
        } catch (ModelNotFoundException) {
            // The transaction fails after batch insertion; the failure event must survive rollback.
        }

        $this->assertDatabaseCount('student_import_batches', 0);
        $event = AuditLog::query()->where('action', 'STUDENT_IMPORT_ATTEMPT_FAILED')->sole();
        $this->assertSameAuditPayload([
            'failure_code' => 'EXECUTION_FAILED',
            'failure_stage' => 'TRANSACTION',
            'file_sha256' => str_repeat('b', 64),
            'total_rows' => 1,
            'invalid_rows' => 0,
        ], $event->new_values);
    }

    public function test_teacher_transaction_rollback_keeps_failure_event_after_batch_row_is_rolled_back(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'teacher-import-rollback-');
        if ($path === false) {
            $this->fail('Unable to allocate temporary import fixture.');
        }

        file_put_contents(
            $path,
            "nama,status_kepegawaian,nip,nik,nuptk,jenis_kelamin,telepon\n".
            "Guru Contoh,PNS,198001012000011001,,,L,\n"
        );

        try {
            try {
                app(TeacherImportService::class)->import(
                    $path,
                    'csv',
                    (string) $this->tenant->id,
                    (string) $this->admin->id
                );
                $this->fail('Missing GURU role should roll back the import batch.');
            } catch (ModelNotFoundException) {
                // The transaction fails after batch insertion; the failure event must survive rollback.
            }

            $this->assertDatabaseCount('teacher_import_batches', 0);
            $event = AuditLog::query()->where('action', 'TEACHER_IMPORT_ATTEMPT_FAILED')->sole();
            $this->assertSameAuditPayload([
                'failure_code' => 'EXECUTION_FAILED',
                'failure_stage' => 'TRANSACTION',
                'file_sha256' => hash_file('sha256', $path),
                'total_rows' => 1,
                'invalid_rows' => 0,
            ], $event->new_values);
        } finally {
            @unlink($path);
        }
    }

    public function test_student_import_button_preview_failure_hook_records_hash_only(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'student-import-audit-');
        if ($path === false) {
            $this->fail('Unable to allocate temporary import fixture.');
        }

        file_put_contents($path, "invalid,headers\nPrivate Student,0001234567\n");

        try {
            app(StudentImportService::class)->recordPreviewFailure($path, 'VALIDATION_REJECTED');

            $event = AuditLog::query()
                ->where('action', 'STUDENT_IMPORT_ATTEMPT_FAILED')
                ->sole();

            $this->assertSame('StudentImportAttempt', $event->entity_type);
            $this->assertSameAuditPayload([
                'failure_code' => 'VALIDATION_REJECTED',
                'failure_stage' => 'PREVIEW',
                'file_sha256' => hash_file('sha256', $path),
            ], $event->new_values);
            $this->assertArrayNotHasKey('source_rows', $event->new_values);
            $this->assertArrayNotHasKey('student_name', $event->new_values);
            $this->assertArrayNotHasKey('nisn', $event->new_values);
        } finally {
            @unlink($path);
        }
    }

    public function test_teacher_preview_rejection_is_audited_with_file_hash_and_without_source_rows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'teacher-import-audit-');
        if ($path === false) {
            $this->fail('Unable to allocate temporary import fixture.');
        }

        file_put_contents($path, "unknown,columns\nPrivate Name,198001012000011001\n");

        try {
            try {
                app(TeacherImportService::class)->import(
                    $path,
                    'csv',
                    (string) $this->tenant->id,
                    (string) $this->admin->id
                );
                $this->fail('Invalid teacher import template must be rejected.');
            } catch (ValidationException) {
                // Expected: preview rejection is recorded without retaining its contents.
            }

            $event = AuditLog::query()
                ->where('action', 'TEACHER_IMPORT_ATTEMPT_FAILED')
                ->sole();

            $this->assertSame('TeacherImportAttempt', $event->entity_type);
            $this->assertSameAuditPayload([
                'failure_code' => 'VALIDATION_REJECTED',
                'failure_stage' => 'PREVIEW',
                'file_sha256' => hash_file('sha256', $path),
            ], $event->new_values);
            $this->assertArrayNotHasKey('rows', $event->new_values);
            $this->assertArrayNotHasKey('exception_message', $event->new_values);
            $this->assertArrayNotHasKey('nip', $event->new_values);
            $this->assertArrayNotHasKey('nik', $event->new_values);
            $this->assertArrayNotHasKey('phone', $event->new_values);
            $this->assertDatabaseCount('teacher_import_batches', 0);
        } finally {
            @unlink($path);
        }
    }
    /**
     * MySQL JSON columns may return associative keys in a different order.
     * Keep the audit contract strict for keys and values without treating
     * JSON object key order as part of the persisted contract.
     */
    private function assertSameAuditPayload(array $expected, mixed $actual): void
    {
        $this->assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

}
