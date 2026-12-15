<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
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

class TeacherAssignmentWindowAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::resetInstance();

        parent::tearDown();
    }

    public function test_assignment_date_window_is_inclusive_and_future_or_expired_assignments_do_not_grant_access(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$user, $profile, $subject, $rombel, $year, $semester] = $this->teacherScope();

        $assignment = $this->assignment(
            $user,
            $profile,
            $subject,
            $rombel,
            $year,
            $semester,
            'ACTIVE',
            '2026-12-03',
            '2026-12-03'
        );

        $this->assertSame([$subject->id], TeacherAccess::assignedSubjectIds($user));
        $this->assertTrue(TeacherAccess::canCreateAssessment(
            $user,
            $subject->id,
            $year->id,
            $semester->id
        ));

        $assignment->update(['starts_at' => '2026-12-04', 'ends_at' => '2026-12-10']);
        $this->assertSame([], TeacherAccess::assignedSubjectIds($user));
        $this->assertFalse(TeacherAccess::canCreateAssessment(
            $user,
            $subject->id,
            $year->id,
            $semester->id
        ));

        $assignment->update([
            'starts_at' => '2026-12-02',
            'ends_at' => '2026-12-02',
        ]);
        $this->assertSame([], TeacherAccess::assignedSubjectIds($user));

        $assignment->update([
            'starts_at' => null,
            'ends_at' => null,
        ]);
        $this->assertSame([$subject->id], TeacherAccess::assignedSubjectIds($user));
    }

    public function test_inactive_assignment_and_mismatched_academic_scope_never_grant_teacher_access(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$user, $profile, $subject, $rombel, $year, $semester] = $this->teacherScope();

        $assignment = $this->assignment(
            $user,
            $profile,
            $subject,
            $rombel,
            $year,
            $semester,
            'INACTIVE',
            '2026-12-01',
            '2026-12-31'
        );

        $this->assertSame([], TeacherAccess::assignedSubjectIds($user));
        $this->assertFalse(TeacherAccess::canCreateAssessment(
            $user,
            $subject->id,
            $year->id,
            $semester->id
        ));
        $this->assertSame([], TeacherAccess::assignedRombelIdsForScope(
            $user,
            $subject->id,
            $year->id,
            $semester->id
        ));

        $otherSubject = Subject::factory()->create(['name' => 'Bahasa Indonesia']);
        $otherYear = AcademicYear::factory()->create(['name' => '2027/2028']);
        $otherSemester = Semester::create([
            'academic_year_id' => $otherYear->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);

        // Reuse the same row: assignment scope uniqueness intentionally excludes status.
        $assignment->update(['status' => 'ACTIVE']);

        $this->assertTrue(TeacherAccess::canCreateAssessment(
            $user,
            $subject->id,
            $year->id,
            $semester->id
        ));
        $this->assertFalse(TeacherAccess::canCreateAssessment(
            $user,
            $otherSubject->id,
            $year->id,
            $semester->id
        ));
        $this->assertFalse(TeacherAccess::canCreateAssessment(
            $user,
            $subject->id,
            $otherYear->id,
            $otherSemester->id
        ));
        $this->assertSame(
            [$rombel->id],
            TeacherAccess::assignedRombelIdsForScope(
                $user,
                $subject->id,
                $year->id,
                $semester->id
            )
        );
        $this->assertSame([], TeacherAccess::assignedRombelIdsForScope(
            $user,
            $otherSubject->id,
            $year->id,
            $semester->id
        ));
    }

    private function teacherScope(): array
    {
        $tenant = Tenant::factory()->create();
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employee_identifier' => '3174010101900001',
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'full_name' => 'Guru Uji Jendela Penugasan',
        ]);

        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $rombel = Rombel::factory()->create(['academic_year_id' => $year->id]);

        return [$user, $profile, $subject, $rombel, $year, $semester];
    }

    private function assignment(
        User $user,
        TeacherProfile $profile,
        Subject $subject,
        Rombel $rombel,
        AcademicYear $year,
        Semester $semester,
        string $status,
        ?string $startsAt,
        ?string $endsAt
    ): TeacherSubjectAssignment {
        return TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'created_by' => $user->id,
        ]);
    }
}
