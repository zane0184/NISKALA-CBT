<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Models\AcademicYear;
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
use Livewire\Livewire;
use Tests\TestCase;

class TeacherDocxCurriculumOverrideTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_docx_preview_component_exposes_safe_curriculum_selection_state_and_fallback(): void
    {
        $fixture = $this->createGuruWithoutCurriculumMaster();
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $reflection = new \ReflectionClass($component);
        $this->assertTrue($reflection->hasMethod('updateQuestionMapping'));
        $this->assertTrue($reflection->hasMethod('curriculumChoicesForPreview'));
        $this->assertSame([], $reflection->getProperty('curriculumCpOptions')->getValue($component));
        $this->assertSame([], $reflection->getProperty('curriculumOutcomeOptions')->getValue($component));

        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $this->assertIsString($view);
        $this->assertStringNotContainsString('Pemetaan CP/TP/ATP tidak digunakan pada CBT tahun berjalan', $view);
        $this->assertStringContainsString('Pemetaan CP/TP/ATP sudah dipilihkan otomatis oleh sistem', $view);
        $this->assertStringContainsString('updateQuestionMapping', $view);
    }

    public function test_missing_curriculum_master_keeps_import_preview_unblocked(): void
    {
        $fixture = $this->createGuruWithoutCurriculumMaster();
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $reflection = new \ReflectionClass($component);
        $method = $reflection->getMethod('curriculumChoicesForPreview');
        $method->setAccessible(true);
        $this->assertSame(
            ['cp_options' => [], 'outcome_options' => []],
            $method->invoke($component)
        );
    }

    private function createGuruWithoutCurriculumMaster(): array
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $viewPermission = Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $role->permissions()->attach([$permission->id, $viewPermission->id]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Override DOCX',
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
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A-DOCX-OVERRIDE',
        ]);
        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        return compact('tenant', 'user', 'profile', 'assignment');
    }
}
