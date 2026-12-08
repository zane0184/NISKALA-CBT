<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamProctorAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ExamProctorAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MonitoringRouteProctorAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'license.testing_bypass' => true,
            'license.pre_activation_2026' => false,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_active_temporary_guru_assignment_allows_monitoring_but_not_admin_recovery_or_teacher_lifecycle_actions(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.proctor.assign']);
        $guru = $this->createUserWithRole($tenant, 'GURU', [
            'exam.monitor',
            'exam.grade',
            'exam.token',
            'exam.assign',
            'exam.manage',
            'question.manage',
        ]);
        $this->createTeacherProfile($guru);

        $exam = $this->createPublishedLockedExam($admin);

        $this->actingAs($admin, 'sanctum');
        $assignment = app(ExamProctorAssignmentService::class)->assign(
            $admin,
            $exam,
            (string) $guru->id,
            now()->subSeconds(30),
            now()->addMinutes(20),
            'Penugasan sementara pengawas ujian kelas lima'
        );

        app(AuditService::class)->log(
            'PROCTOR_MONITOR_ROUTE_EVENT',
            'Exam',
            (string) $exam->id,
            null,
            ['operational_event' => 'visible']
        );

        $this->assertSame('ACTIVE', $assignment->status);

        $createdEvent = AuditLog::query()->where('action', 'EXAM_PROCTOR_ASSIGNMENT_CREATE')->sole();
        $this->assertSame($admin->id, $createdEvent->user_id);
        $this->assertSame('USER', $createdEvent->actor_type);
        $this->assertSame($admin->name, $createdEvent->actor_name_snapshot);
        $this->assertNull($createdEvent->old_values);
        $this->assertSame([
            'assignment_reason' => 'Penugasan sementara pengawas ujian kelas lima',
            'exam_id' => $exam->id,
            'expires_at' => $assignment->expires_at->toISOString(),
            'id' => $assignment->id,
            'proctor_user_id' => $guru->id,
            'revoked_at' => null,
            'starts_at' => $assignment->starts_at->toISOString(),
            'status' => 'ACTIVE',
        ], $this->normalizeAuditPayload($createdEvent->new_values));
        $this->assertArrayNotHasKey('tenant_id', $createdEvent->new_values);
        $this->assertArrayNotHasKey('assigned_by', $createdEvent->new_values);
        $this->assertSame('Penugasan sementara pengawas ujian kelas lima', $createdEvent->new_values['assignment_reason']);

        $this->assertTrue($guru->hasExactRole('GURU'));
        $this->assertFalse($guru->hasExactRole('PROKTOR'));

        $this->actingAs($guru, 'sanctum');
        $response = $this->getJson($this->monitoringEventsUrl($exam));

        $response->assertOk()
            ->assertJsonPath('success', true);

        // Several audit events may share the same database timestamp precision.
        // Assert by action instead of depending on a position in the paginator.
        $routeEvent = collect($response->json('data.data'))
            ->firstWhere('action', 'PROCTOR_MONITOR_ROUTE_EVENT');
        $this->assertNotNull($routeEvent);
        $this->assertSame('USER', $routeEvent['actor_type']);
        $this->assertSame($admin->name, $routeEvent['actor_name_snapshot']);

        $assignmentEvent = collect($response->json('data.data'))
            ->firstWhere('action', 'EXAM_PROCTOR_ASSIGNMENT_CREATE');
        $this->assertNotNull($assignmentEvent);
        $this->assertSame('ExamProctorAssignment', $assignmentEvent['entity_type']);
        $this->assertArrayNotHasKey('old_values', $assignmentEvent);
        $this->assertArrayNotHasKey('new_values', $assignmentEvent);
        $this->assertArrayNotHasKey('ip_address', $assignmentEvent);
        $this->assertArrayNotHasKey('user_agent', $assignmentEvent);

        $this->assertTrue(Gate::forUser($guru)->allows('monitor', $exam));
        $this->assertTrue(Gate::forUser($guru)->allows('controlAttempt', $exam));
        $this->assertFalse(Gate::forUser($guru)->allows('resetAttempt', $exam));
        $this->assertFalse(Gate::forUser($guru)->allows('extendAttemptTime', $exam));
        $this->assertFalse(Gate::forUser($guru)->allows('publishResults', $exam));
        $this->assertFalse(Gate::forUser($guru)->allows('generateToken', $exam));

        $this->actingAs($admin, 'sanctum');
        app(ExamProctorAssignmentService::class)->revoke(
            $admin,
            $exam,
            $assignment,
            'Penugasan selesai dan dicabut oleh admin'
        );

        $revokedEvent = AuditLog::query()->where('action', 'EXAM_PROCTOR_ASSIGNMENT_REVOKE')->sole();
        $this->assertSame($admin->id, $revokedEvent->user_id);
        $this->assertSame('ACTIVE', $revokedEvent->old_values['status']);
        $this->assertSame('REVOKED', $revokedEvent->new_values['status']);
        $this->assertSame($exam->id, $revokedEvent->old_values['exam_id']);
        $this->assertSame($guru->id, $revokedEvent->old_values['proctor_user_id']);
        $this->assertNull($revokedEvent->old_values['revoked_at']);
        $this->assertNotNull($revokedEvent->new_values['revoked_at']);
        $this->assertSame('Penugasan sementara pengawas ujian kelas lima', $revokedEvent->old_values['assignment_reason']);
        $this->assertSame('Penugasan selesai dan dicabut oleh admin', $revokedEvent->new_values['revoke_reason']);
        $this->assertArrayNotHasKey('revoked_by', $revokedEvent->new_values);
        $this->assertArrayNotHasKey('tenant_id', $revokedEvent->new_values);

        $this->actingAs($guru, 'sanctum');
        $this->getJson($this->monitoringEventsUrl($exam))->assertForbidden();

        $this->assertDatabaseHas('exam_proctor_assignments', [
            'id' => $assignment->id,
            'status' => 'REVOKED',
        ]);

        $this->actingAs($admin, 'sanctum');
        $renewed = app(ExamProctorAssignmentService::class)->assign(
            $admin,
            $exam,
            (string) $guru->id,
            now()->addMinute(),
            now()->addMinutes(15),
            'Penugasan pengawas diperbarui untuk sesi lanjutan'
        );

        $renewedEvent = AuditLog::query()->where('action', 'EXAM_PROCTOR_ASSIGNMENT_RENEW')->sole();
        $this->assertSame($admin->id, $renewedEvent->user_id);
        $this->assertSame('REVOKED', $renewedEvent->old_values['status']);
        $this->assertSame('ACTIVE', $renewedEvent->new_values['status']);
        $this->assertNotNull($renewedEvent->old_values['revoked_at']);
        $this->assertNull($renewedEvent->new_values['revoked_at']);
        $this->assertSame($renewed->id, $renewedEvent->new_values['id']);
        $this->assertSame($guru->id, $renewedEvent->new_values['proctor_user_id']);
        $this->assertSame('Penugasan selesai dan dicabut oleh admin', $renewedEvent->old_values['revoke_reason']);
        $this->assertSame('Penugasan pengawas diperbarui untuk sesi lanjutan', $renewedEvent->new_values['assignment_reason']);
        $this->assertNull($renewedEvent->new_values['revoke_reason']);
        $this->assertArrayNotHasKey('tenant_id', $renewedEvent->new_values);
    }

    public function test_teacher_dashboard_right_cards_are_constrained_at_medium_breakpoints(): void
    {
        $source = file_get_contents(resource_path('views/livewire/teacher/portal-dashboard.blade.php'));

        $this->assertStringContainsString('grid min-w-0 grid-cols-1 gap-4 overflow-x-hidden xl:grid-cols-12', $source);
        $this->assertStringContainsString('min-w-0 overflow-hidden xl:col-span-5 p-5', $source);
        $this->assertStringContainsString('Agenda & Notifikasi', $source);
        $this->assertStringContainsString('Periode Akademik', $source);
        $this->assertStringNotContainsString('lg:grid-cols-[1.3fr_1fr]', $source);
    }

    public function test_teacher_sidebar_separates_daily_monitoring_and_assigned_centralized_supervision(): void
    {
        $source = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $assessmentMenu = substr(
            $source,
            strpos($source, '<summary>Perangkat Asesmen</summary>'),
            strpos($source, '<summary>Hasil dan Analitik</summary>') - strpos($source, '<summary>Perangkat Asesmen</summary>')
        );

        $this->assertStringContainsString('Bank Soal', $assessmentMenu);
        $this->assertStringContainsString('Asesmen & Ujian', $assessmentMenu);
        $this->assertStringContainsString('Monitoring Ujian Harian', $assessmentMenu);
        $this->assertStringContainsString('Tugas Mengawas (Ujian Serentak)', $assessmentMenu);
        $this->assertStringNotContainsString('Proktor', $source);
        $this->assertStringNotContainsString('Monitoring Ujian / Ruang', $source);
    }

    public function test_daily_exam_allows_owning_teacher_but_centralized_exam_requires_explicit_assignment(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.proctor.assign']);
        $teacher = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor']);
        $this->createTeacherProfile($teacher);
        $dailyExam = $this->createPublishedLockedExam($admin);
        $dailyExam->update(['created_by' => $teacher->id]);
        $dailyExam->assessment->update([
            'assessment_type' => 'DAILY',
            'activity_name' => 'Ulangan Harian',
        ]);

        $this->assertTrue(Gate::forUser($teacher)->allows('monitor', $dailyExam));

        $centralExam = $this->createPublishedLockedExam($admin);
        $centralExam->update([
            'is_school_wide' => true,
            'end_at' => now()->addHours(3),
        ]);
        $this->assertFalse(Gate::forUser($teacher)->allows('monitor', $centralExam));

        $this->actingAs($admin, 'sanctum');
        app(ExamProctorAssignmentService::class)->assign(
            $admin,
            $centralExam,
            (string) $teacher->id,
            now()->addMinutes(5),
            now()->addHours(2),
            'Penugasan eksplisit ruang ujian serentak'
        );

        // The assignment intentionally starts in five minutes; advance the test clock
        // so the policy evaluates it inside its valid monitoring window.
        $this->travel(6)->minutes();

        $this->assertTrue(Gate::forUser($teacher)->allows('monitor', $centralExam));
    }

    public function test_guru_without_temporary_assignment_cannot_access_monitoring_route(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', []);
        $guru = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor']);
        $exam = $this->createPublishedLockedExam($admin);

        $this->actingAs($guru, 'sanctum');

        $this->getJson($this->monitoringEventsUrl($exam))->assertForbidden();
    }

    public function test_future_temporary_assignment_does_not_grant_monitoring_before_its_start_time(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.proctor.assign']);
        $guru = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor']);
        $this->createTeacherProfile($guru);

        $exam = $this->createPublishedLockedExam($admin);

        $this->actingAs($admin, 'sanctum');
        $assignment = app(ExamProctorAssignmentService::class)->assign(
            $admin,
            $exam,
            (string) $guru->id,
            now()->addMinutes(5),
            now()->addMinutes(25),
            'Penugasan pengawas dimulai lima menit lagi'
        );

        $this->assertSame('ACTIVE', $assignment->status);
        $this->assertTrue($assignment->starts_at->isFuture());

        $this->actingAs($guru, 'sanctum');
        $this->getJson($this->monitoringEventsUrl($exam))->assertForbidden();
    }

    public function test_guru_without_exam_assignment_cannot_monitor_the_exam(): void
    {
        $tenantA = $this->createTenant();
        $guruA = $this->createUserWithRole($tenantA, 'GURU', ['exam.monitor']);

        $tenantB = $this->createTenant();
        $adminB = $this->createUserWithRole($tenantB, 'ADMIN_MADRASAH', []);
        $examB = $this->createPublishedLockedExam($adminB);

        $this->actingAs($guruA, 'sanctum');

        $this->getJson($this->monitoringEventsUrl($examB))->assertForbidden();
    }

    public function test_monitoring_route_enforces_authentication_active_user_and_license_middleware(): void
    {
        $tenant = $this->createTenant();
        $inactiveGuru = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor'], false);
        $activeGuru = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor'], true);
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', []);
        $exam = $this->createPublishedLockedExam($admin);
        $url = $this->monitoringEventsUrl($exam);

        $this->getJson($url)->assertUnauthorized();

        $this->actingAs($inactiveGuru, 'sanctum');
        $this->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

        config(['license.testing_bypass' => false]);
        $this->actingAs($activeGuru, 'sanctum');
        $this->getJson($url)
            ->assertStatus(423)
            ->assertJsonPath('code', 'LICENSE_NOT_ACTIVATED');
    }

    public function test_monitoring_api_supports_browser_sessions_and_dashboard_uses_current_controls(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.monitor']);
        $exam = $this->createPublishedLockedExam($admin);

        $monitoringRoutes = [
            ['GET', '/api/v1/exams/'.$exam->id.'/monitoring'],
            ['GET', '/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/login-cards/pdf'],
            ['GET', '/api/v1/exams/'.$exam->id.'/monitoring/participants'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/rooms/assign'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/participants/'.Str::uuid().'/delivery-mode'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/participants/'.Str::uuid().'/attendance'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/participants/'.Str::uuid().'/makeup-exam'],
            ['GET', '/api/v1/exams/'.$exam->id.'/monitoring/attempts/'.Str::uuid()],
            ['GET', '/api/v1/exams/'.$exam->id.'/monitoring/events'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/attempts/'.Str::uuid().'/release-device'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/attempts/'.Str::uuid().'/unlock'],
            ['POST', '/api/v1/exams/'.$exam->id.'/monitoring/attempts/'.Str::uuid().'/force-submit'],
        ];

        foreach ($monitoringRoutes as [$method, $uri]) {
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            $middleware = $route->gatherMiddleware();

            $this->assertContains('web', $middleware, $uri);
            $this->assertContains('auth:sanctum,web', $middleware, $uri);
        }

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/exams/'.$exam->id.'/monitoring')
            ->assertOk()
            ->assertJsonPath('success', true);

        $view = file_get_contents(resource_path('views/monitoring/dashboard.blade.php'));
        $headerStart = strpos($view, '<!-- Header -->');
        $summaryStart = strpos($view, '<!-- Summary Cards Grid -->');
        $header = substr($view, $headerStart, $summaryStart - $headerStart);

        $this->assertStringContainsString('← Kembali', $header);
        $this->assertStringContainsString('Cetak Berita Acara', $header);
        $this->assertStringNotContainsString('Cetak Kartu Login', $header);
        $this->assertStringContainsString('Pengawas / Guru Pengawas', $view);
        $this->assertStringNotContainsString('Proktor dapat', $view);
        $this->assertStringContainsString("credentials: 'same-origin'", $view);
        $this->assertStringContainsString("'X-CSRF-TOKEN'", $view);
    }

    public function test_overlapping_exam_assignments_for_the_same_proctor_return_structured_validation_errors(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.proctor.assign']);
        $guru = $this->createUserWithRole($tenant, 'GURU', ['exam.monitor']);
        $this->createTeacherProfile($guru);
        $firstExam = $this->createPublishedLockedExam($admin);
        $secondExam = $this->createPublishedLockedExam($admin);

        $this->actingAs($admin, 'sanctum');
        $service = app(ExamProctorAssignmentService::class);
        $service->assign($admin, $firstExam, (string) $guru->id, now()->addMinutes(5), now()->addMinutes(25), 'Penugasan pengawas untuk ujian pertama');

        try {
            $service->assign($admin, $secondExam, (string) $guru->id, now()->addMinutes(10), now()->addMinutes(30), 'Penugasan pengawas untuk ujian kedua');
            $this->fail('Bentrok jadwal pengawas harus ditolak dengan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('selectedProctorId', $exception->errors());
            $this->assertStringContainsString('bertumpang tindih', $exception->errors()['selectedProctorId'][0]);
        }
    }

    public function test_active_web_routes_do_not_reference_removed_operator_or_proktor_roles(): void
    {
        $routes = file_get_contents(base_path('routes/web.php'));
        $this->assertIsString($routes);
        $this->assertDoesNotMatchRegularExpression('/\b(?:Operator|Proktor)\b/i', $routes);
    }

    private function normalizeAuditPayload(?array $payload): array
    {
        $payload ??= [];
        ksort($payload);

        return $payload;
    }

    private function createTenant(): Tenant
    {
        $tenant = Tenant::factory()->create();

        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        return $tenant;
    }

    private function createUserWithRole(Tenant $tenant, string $roleName, array $permissionNames, bool $active = true): User
    {
        $context = app(TenantContext::class);
        $context->setTenantId((string) $tenant->id);

        $user = User::factory()->create(['is_active' => $active]);
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName]);

        $permissionIds = [];
        foreach ($permissionNames as $permissionName) {
            $permission = Permission::firstOrCreate(
                ['name' => $permissionName],
                ['label' => $permissionName]
            );
            $permissionIds[] = $permission->id;
        }

        $role->permissions()->sync($permissionIds);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function createTeacherProfile(User $guru): TeacherProfile
    {
        return TeacherProfile::create([
            'user_id' => $guru->id,
            'employee_identifier' => '123456789012345678',
            'employment_status' => 'PNS',
            'nip' => '123456789012345678',
            'full_name' => $guru->name,
        ]);
    }

    private function createPublishedLockedExam(User $admin): Exam
    {
        return Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subMinute(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);
    }

    private function monitoringEventsUrl(Exam $exam): string
    {
        return '/api/v1/exams/' . $exam->id . '/monitoring/events';
    }
}
