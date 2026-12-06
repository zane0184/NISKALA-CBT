<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Phase;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Security\TeacherAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TeacherAccessExactRombelAssignmentScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::resetInstance();

        parent::tearDown();
    }

    public function test_assessment_rombel_access_requires_the_exact_active_assignment_scope(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $role = Role::firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900007',
            'employee_identifier' => '3174010101900007',
            'full_name' => 'Guru Uji Scope Rombel',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $otherSubject = Subject::factory()->create(['name' => 'Bahasa Indonesia']);
        $assignedRombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A',
        ]);
        $otherRombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-B',
        ]);

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $assignedRombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => '2026-12-03',
            'ends_at' => '2026-12-03',
            'created_by' => $user->id,
        ]);

        $assessment = Assessment::create([
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'assessment_type' => 'SUMATIF',
            'title' => 'Asesmen Scope Rombel',
            'status' => 'DRAFT',
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        $this->assertTrue(
            TeacherAccess::canAssignRombelForAssessment($user, $assignedRombel, $assessment)
        );
        $this->assertFalse(
            TeacherAccess::canAssignRombelForAssessment($user, $otherRombel, $assessment),
            'A teacher must not combine a valid subject assignment with a different rombel.'
        );

        $assessment->update(['subject_id' => $otherSubject->id]);
        $this->assertFalse(
            TeacherAccess::canAssignRombelForAssessment($user, $assignedRombel, $assessment),
            'Assessment subject must match the exact assignment tuple.'
        );

        $assessment->update(['subject_id' => $subject->id]);
        $assignment->update(['status' => 'INACTIVE']);
        $this->assertFalse(
            TeacherAccess::canAssignRombelForAssessment($user, $assignedRombel, $assessment),
            'Inactive assignment must not grant assessment-to-rombel access.'
        );
    }
}
