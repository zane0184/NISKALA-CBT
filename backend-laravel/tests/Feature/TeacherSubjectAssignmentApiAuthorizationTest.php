<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeacherSubjectAssignmentApiAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);

        $this->tenant = Tenant::factory()->create();
        $this->setTenantContext($this->tenant);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();

        parent::tearDown();
    }

    public function test_admin_can_monitor_assignments_but_cannot_create_update_or_deactivate_them_through_api(): void
    {
        [$teacher, $profile] = $this->teacher('198801012010011201');
        $scope = $this->academicScope();
        $assignment = $this->assignment($profile, $teacher, $scope);

        $adminRole = Role::firstOrCreate(
            ['name' => 'ADMIN_MADRASAH'],
            ['label' => 'Admin Madrasah']
        );
        $permission = Permission::firstOrCreate(
            ['name' => 'academic.manage'],
            ['label' => 'Kelola data akademik']
        );
        $adminRole->permissions()->syncWithoutDetaching([$permission->id]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach($adminRole->id);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/teacher-subject-assignments')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $payload = $this->payload($profile, $scope);

        $this->postJson('/api/v1/teacher-subject-assignments', $payload)
            ->assertForbidden();

        $this->putJson('/api/v1/teacher-subject-assignments/'.$assignment->id, [
            'status' => 'INACTIVE',
        ])->assertForbidden();

        $this->deleteJson('/api/v1/teacher-subject-assignments/'.$assignment->id)
            ->assertForbidden();

        $this->assertDatabaseHas('teacher_subject_assignments', [
            'id' => $assignment->id,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_teacher_api_creation_is_bound_to_the_authenticated_canonical_profile(): void
    {
        [$teacher, $profile] = $this->teacher('198801012010011202');
        [, $otherProfile] = $this->teacher('198801012010011203');
        $scope = $this->academicScope();

        Sanctum::actingAs($teacher);

        $this->postJson('/api/v1/teacher-subject-assignments', $this->payload($otherProfile, $scope))
            ->assertForbidden();

        $this->assertDatabaseMissing('teacher_subject_assignments', [
            'teacher_profile_id' => $otherProfile->id,
            'subject_id' => $scope['subject']->id,
        ]);

        $this->postJson('/api/v1/teacher-subject-assignments', $this->payload($profile, $scope))
            ->assertCreated()
            ->assertJsonPath('data.teacher_profile_id', $profile->id);

        $this->assertDatabaseHas('teacher_subject_assignments', [
            'teacher_profile_id' => $profile->id,
            'subject_id' => $scope['subject']->id,
            'rombel_id' => $scope['rombel']->id,
            'academic_year_id' => $scope['year']->id,
            'semester_id' => $scope['semester']->id,
            'created_by' => $teacher->id,
        ]);
    }

    public function test_teacher_can_only_read_and_deactivate_own_assignment(): void
    {
        [$teacher, $profile] = $this->teacher('198801012010011204');
        [$otherTeacher, $otherProfile] = $this->teacher('198801012010011205');
        $scope = $this->academicScope();

        $ownAssignment = $this->assignment($profile, $teacher, $scope);
        $otherAssignment = $this->assignment($otherProfile, $otherTeacher, $scope);

        Sanctum::actingAs($teacher);

        $this->getJson('/api/v1/teacher-subject-assignments')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $ownAssignment->id);

        $this->getJson('/api/v1/teacher-subject-assignments/'.$otherAssignment->id)
            ->assertForbidden();

        $this->putJson('/api/v1/teacher-subject-assignments/'.$otherAssignment->id, [
            'status' => 'INACTIVE',
        ])->assertNotFound();

        $this->deleteJson('/api/v1/teacher-subject-assignments/'.$otherAssignment->id)
            ->assertNotFound();

        $this->deleteJson('/api/v1/teacher-subject-assignments/'.$ownAssignment->id)
            ->assertOk();

        $this->assertDatabaseHas('teacher_subject_assignments', [
            'id' => $ownAssignment->id,
            'status' => 'INACTIVE',
        ]);
        $this->assertDatabaseHas('teacher_subject_assignments', [
            'id' => $otherAssignment->id,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_teacher_cannot_change_assignment_scope_after_an_assessment_references_it(): void
    {
        [$teacher, $profile] = $this->teacher('198801012010011207');
        $scope = $this->academicScope();
        $assignment = $this->assignment($profile, $teacher, $scope);
        $otherSubject = Subject::factory()->create([
            'name' => 'Bahasa Indonesia',
            'status' => 'ACTIVE',
        ]);

        Assessment::create([
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $scope['subject']->id,
            'academic_year_id' => $scope['year']->id,
            'semester_id' => $scope['semester']->id,
            'assessment_type' => 'SUMATIF',
            'title' => 'Asesmen yang mengunci scope penugasan',
            'status' => 'DRAFT',
            'created_by' => $teacher->id,
            'tenant_curriculum_registration_id' => null,
            'curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        Sanctum::actingAs($teacher);

        $this->putJson('/api/v1/teacher-subject-assignments/'.$assignment->id, [
            'subject_id' => $otherSubject->id,
        ])->assertStatus(422);

        $this->assertDatabaseHas('teacher_subject_assignments', [
            'id' => $assignment->id,
            'subject_id' => $scope['subject']->id,
            'rombel_id' => $scope['rombel']->id,
            'academic_year_id' => $scope['year']->id,
            'semester_id' => $scope['semester']->id,
        ]);
    }

    public function test_teacher_api_rejects_accounts_with_multiple_portal_roles(): void
    {
        [$teacher] = $this->teacher('198801012010011206');

        $adminRole = Role::firstOrCreate(
            ['name' => 'ADMIN_MADRASAH'],
            ['label' => 'Admin Madrasah']
        );
        $teacher->roles()->attach($adminRole->id);

        Sanctum::actingAs($teacher);

        $this->getJson('/api/v1/teacher-subject-assignments')->assertForbidden();
        $this->postJson('/api/v1/teacher-subject-assignments', [])->assertForbidden();
    }

    private function setTenantContext(Tenant $tenant): void
    {
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);
    }

    private function teacher(string $nip): array
    {
        $role = Role::firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'PNS',
            'nip' => $nip,
            'nik' => null,
            'employee_identifier' => $nip,
            'full_name' => 'Guru API Uji '.$nip,
        ]);

        return [$user, $profile];
    }

    private function academicScope(): array
    {
        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create([
            'curriculum_id' => $curriculum->id,
            'code' => 'FASE_A',
            'name' => 'Fase A',
        ]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'level' => 1,
            'name' => 'Kelas 1',
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create([
            'name' => 'Matematika',
            'status' => 'ACTIVE',
        ]);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'I-A',
            'status' => 'ACTIVE',
        ]);

        return compact('year', 'semester', 'subject', 'rombel');
    }

    private function payload(TeacherProfile $profile, array $scope): array
    {
        return [
            'teacher_profile_id' => $profile->id,
            'subject_id' => $scope['subject']->id,
            'rombel_id' => $scope['rombel']->id,
            'academic_year_id' => $scope['year']->id,
            'semester_id' => $scope['semester']->id,
            'starts_at' => '2026-12-03',
            'ends_at' => '2027-06-30',
            'status' => 'ACTIVE',
        ];
    }

    private function assignment(TeacherProfile $profile, User $creator, array $scope): TeacherSubjectAssignment
    {
        return TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $scope['subject']->id,
            'rombel_id' => $scope['rombel']->id,
            'academic_year_id' => $scope['year']->id,
            'semester_id' => $scope['semester']->id,
            'starts_at' => '2026-12-03',
            'ends_at' => '2027-06-30',
            'status' => 'ACTIVE',
            'created_by' => $creator->id,
        ]);
    }
}
