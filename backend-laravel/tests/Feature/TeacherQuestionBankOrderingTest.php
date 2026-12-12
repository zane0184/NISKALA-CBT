<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Services\Questions\DocxQuestionParser;
use App\Services\Questions\DocxQuestionTemplate;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\MediaAsset;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\ExamQuestionSnapshot;
use App\Http\Controllers\Api\V1\ExamAnswerController;
use App\Services\ScoringService;
use ReflectionMethod;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class TeacherQuestionBankOrderingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_bank_questions_are_numbered_and_docx_source_order_is_preserved(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($component);
        $this->assertIsString($view);

        $this->assertStringContainsString('question_docx_import_batches batches', $component);
        $this->assertStringContainsString('batches.teacher_subject_assignment_id', $component);
        $this->assertStringContainsString('questions.created_at) ASC', $component);
        $this->assertStringContainsString("$.source_file_sha256", $component);
        $this->assertStringContainsString("$.source_locator.sequence", $component);
        $this->assertStringContainsString("$.source_question_number", $component);
        $this->assertStringNotContainsString("->latest()->paginate(12)", $component);

        $this->assertStringContainsString('@forelse($questions as $questionIndex => $q)', $view);
        $this->assertStringContainsString("metadata['import_source'] ?? null) === 'DOCX'", $view);
        $this->assertStringContainsString("metadata['source_question_number'] ?? 0", $view);
        $this->assertStringContainsString('$questions->firstItem() + $questionIndex', $view);
        $this->assertStringContainsString("metadata['source_question_number']", $view);
    }
    public function test_bank_view_explains_blocked_docx_features_without_offering_review_override(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString("metadata['rich_content']['blocked_features']", $view);
        $this->assertStringContainsString('tidak dapat diterbitkan maupun dibuka blokirnya', $view);
        $this->assertStringContainsString('Saya sudah memeriksa konten DOCX', $view);
    }


    public function test_teacher_copies_question_to_parallel_class_with_target_year_semester_and_rejects_wrong_grade_or_subject(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $tenantContext = new TenantContext();
        $tenantContext->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $tenantContext);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $viewPermission = Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $managePermission = Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $role->permissions()->attach([$viewPermission->id, $managePermission->id]);
        $user->roles()->attach($role->id);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900091',
            'employee_identifier' => '3174010101900091',
            'full_name' => 'Guru Integrasi Salin Soal',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade4 = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 4', 'level' => 4]);
        $grade5 = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 5', 'level' => 5]);
        $grade3 = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 3', 'level' => 3]);

        $sourceYear = AcademicYear::factory()->create(['name' => '2025/2026', 'is_active' => false]);
        $targetYear = AcademicYear::factory()->create(['name' => '2026/2027', 'is_active' => true]);
        $sourceSemester = Semester::create(['academic_year_id' => $sourceYear->id, 'term' => 'GANJIL', 'is_active' => false]);
        $targetSemester = Semester::create(['academic_year_id' => $targetYear->id, 'term' => 'GENAP', 'is_active' => true]);

        $math = Subject::factory()->create(['name' => 'Matematika', 'code' => 'MAT-SALIN-01']);
        $science = Subject::factory()->create(['name' => 'IPAS', 'code' => 'IPAS-SALIN-01']);

        $multiCurriculum = MultiCurriculum::create([
            'tenant_id' => $tenant->id, 'code' => 'TEST-SALIN', 'name' => 'Kurikulum Test Salin', 'status' => 'ACTIVE',
        ]);
        $multiVersion = MultiCurriculumVersion::create([
            'tenant_id' => $tenant->id, 'multi_curriculum_id' => $multiCurriculum->id,
            'version_code' => 'TEST-1', 'title' => 'Kurikulum Test Salin V1', 'status' => 'ACTIVE',
        ]);
        $structure = MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id, 'multi_curriculum_version_id' => $multiVersion->id,
            'node_type' => 'SUBJECT', 'code' => 'MAT-TEST', 'title' => 'Matematika', 'status' => 'ACTIVE',
        ]);
        $outcome = MultiLearningOutcome::create([
            'tenant_id' => $tenant->id, 'multi_curriculum_structure_id' => $structure->id,
            'multi_curriculum_version_id' => $multiVersion->id, 'code' => 'CP-MAT-TEST',
            'outcome_type' => 'CP', 'description' => 'Capaian pembelajaran test', 'status' => 'ACTIVE',
        ]);
        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id, 'multi_curriculum_version_id' => $multiVersion->id,
            'curriculum_owner_id' => $tenant->id, 'status' => 'ACTIVE', 'registered_at' => now(),
        ]);

        $makeAssignment = function (string $name, GradeLevel $grade, Subject $subject, AcademicYear $year, Semester $semester) use ($profile, $user, $registration, $multiVersion, $tenant) {
            $rombel = Rombel::factory()->create([
                'academic_year_id' => $year->id, 'grade_level_id' => $grade->id, 'name' => $name,
            ]);

            return TeacherSubjectAssignment::create([
                'teacher_profile_id' => $profile->id,
                'subject_id' => $subject->id,
                'rombel_id' => $rombel->id,
                'academic_year_id' => $year->id,
                'semester_id' => $semester->id,
                'status' => 'ACTIVE',
                'starts_at' => now()->subDay()->toDateString(),
                'ends_at' => now()->addMonth()->toDateString(),
                'created_by' => $user->id,
                'tenant_curriculum_registration_id' => $registration->id,
                'multi_curriculum_version_id' => $multiVersion->id,
                'curriculum_owner_id' => $tenant->id,
            ]);
        };

        $sourceAssignment = $makeAssignment('IV-A', $grade4, $math, $sourceYear, $sourceSemester);
        $parallelAssignment = $makeAssignment('IV-B', $grade4, $math, $targetYear, $targetSemester);
        $grade5Assignment = $makeAssignment('V-A', $grade5, $math, $targetYear, $targetSemester);
        $grade3Assignment = $makeAssignment('III-A', $grade3, $math, $targetYear, $targetSemester);
        $sameRombelCurrentAssignment = $makeAssignment('IV-A', $grade4, $math, $targetYear, $targetSemester);
        $parallelAssignmentC = $makeAssignment('IV-C', $grade4, $math, $targetYear, $targetSemester);
        $otherSubjectAssignment = $makeAssignment('IV-D', $grade4, $science, $targetYear, $targetSemester);
        $foreignUser = User::factory()->create(['is_active' => true]);
        $foreignProfile = TeacherProfile::create([
            'user_id' => $foreignUser->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900092',
            'employee_identifier' => '3174010101900092',
            'full_name' => 'Guru Lain',
        ]);
        $foreignRombel = Rombel::factory()->create([
            'academic_year_id' => $targetYear->id,
            'grade_level_id' => $grade4->id,
            'name' => 'IV-Z',
        ]);
        $foreignAssignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $foreignProfile->id,
            'subject_id' => $math->id,
            'rombel_id' => $foreignRombel->id,
            'academic_year_id' => $targetYear->id,
            'semester_id' => $targetSemester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $foreignUser->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $multiVersion->id,
            'curriculum_owner_id' => $tenant->id,
        ]);

        $source = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'SALIN-SOURCE-' . Str::upper(Str::random(8)),
            'status' => 'DRAFT',
            'visibility' => 'PRIVATE',
            'curriculum_id' => $curriculum->id,
            'subject_id' => $math->id,
            'phase_id' => $phase->id,
            'grade_level_id' => $grade4->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $sourceVersion = QuestionVersion::create([
            'question_id' => $source->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 2 + 2?',
            'explanation' => 'Penjelasan jawaban.',
            'default_points' => 4,
            'metadata' => [
                'curriculum_mapping' => ['teacher_subject_assignment_id' => $sourceAssignment->id],
                'stimulus' => ['id' => 'stimulus-bersama-01', 'content' => 'Wacana yang dipakai bersama oleh dua soal.'],
            ],
            'status' => 'PUBLISHED',
            'is_current' => true,
            'created_by' => $user->id,
        ]);
        QuestionOption::create([
            'question_version_id' => $sourceVersion->id, 'option_key' => 'A', 'content' => 'Empat',
            'is_correct' => true, 'sequence' => 1, 'score_weight' => 1.75, 'metadata' => ['source' => 'integration'],
        ]);
        QuestionOption::create([
            'question_version_id' => $sourceVersion->id, 'option_key' => 'B', 'content' => 'Lima',
            'is_correct' => false, 'sequence' => 2, 'score_weight' => 0.25, 'metadata' => ['source' => 'integration'],
        ]);
        $media = MediaAsset::create([
            'owner_type' => 'QUESTION', 'owner_id' => $source->id,
            'file_name' => 'question-copy.png', 'original_name' => 'question-copy.png',
            'storage_path' => 'questions/question-copy.png', 'mime_type' => 'image/png',
            'extension' => 'png', 'file_size' => 128, 'disk' => 'local', 'uploaded_by' => $user->id,
        ]);
        $sourceVersion->media()->attach($media->id, [
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'role' => 'STEM', 'sequence' => 2,
        ]);
        QuestionVersionCurriculumMapping::create([
            'tenant_id' => $tenant->id,
            'question_version_id' => $sourceVersion->id,
            'teacher_subject_assignment_id' => $sourceAssignment->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $multiVersion->id,
            'curriculum_owner_id' => $tenant->id,
            'multi_learning_outcome_id' => $outcome->id,
            'academic_year_id' => $sourceYear->id,
            'semester_id' => $sourceSemester->id,
            'mapping_role' => 'CP',
            'weight' => 1,
            'is_primary' => true,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user);
        $component = Livewire::test(QuestionBank::class)
            ->call('copyQuestion', $source->id)
            ->assertSet('copySourceAcademicYearId', $sourceYear->id)
            ->assertSet('copySourceSemester', $sourceSemester->id)
            ->assertSet('copySourceSubjectId', $math->id)
            ->assertSet('copySourceGradeLevel', $grade4->id)
            ->assertSet('copySourceAssignmentId', $sourceAssignment->id)
            ->assertSet('copyTargetSubjectId', $math->id)
            ->assertSet('copyTargetGradeLevel', $grade4->id)
            ->assertSet('copyTargetAcademicYearId', $targetYear->id)
            ->assertSet('copyTargetSemesterId', $targetSemester->id)
            ->assertDontSee('IV-Z')
            ->assertSee('Mata Pelajaran Tujuan')
            ->assertSee('Tingkatan Kelas Tujuan')
            ->assertSee('Periode Aktif:')
            ->assertDontSee('Tahun Ajaran Tujuan')
            ->assertDontSee('Semester Tujuan')
            ->set('copyTargetAssignmentId', $parallelAssignment->id)
            ->call('confirmCopyQuestion')
            ->assertHasNoErrors()
            ->assertSet('showCopyModal', false);

        // Empty target selections must remain ordinary Livewire validation
        // inside the open modal, not an unhandled HTTP 422 response.
        Livewire::test(QuestionBank::class)
            ->set('assignmentFilter', '') // Semua Penugasan
            ->call('copyQuestion', $source->id)
            ->set('copyTargetAssignmentId', null)
            ->call('confirmCopyQuestion')
            ->assertHasErrors(['copyTargetAssignmentId'])
            ->assertSet('showCopyModal', true)
            ->assertSee('Pilih rombel tujuan');

        Livewire::test(QuestionBank::class)
            ->set('assignmentFilter', '') // Semua Penugasan
            ->call('openBulkCopyModal')
            ->set('bulkCopyTargetAssignmentIds', [])
            ->call('confirmBulkCopy')
            ->assertHasErrors(['bulkCopyTargetAssignmentIds'])
            ->assertSet('showBulkCopyModal', true)
            ->assertSee('Penugasan Tujuan');

        $copied = Question::query()->where('question_code', 'like', 'SALIN-%')
            ->where('id', '!=', $source->id)->latest()->firstOrFail();
        $copiedVersion = $copied->currentVersion()->with(['options', 'media', 'curriculumMappings'])->firstOrFail();

        $this->assertSame('DRAFT', $copied->status);
        $this->assertSame('DRAFT', $copiedVersion->status);
        $this->assertSame($grade4->id, $copied->grade_level_id);
        $this->assertSame('Berapakah 2 + 2?', $copiedVersion->stem);
        $this->assertSame(4.0, (float) $copiedVersion->default_points);
        $this->assertSame(['A', 'B'], $copiedVersion->options->pluck('option_key')->all());
        $this->assertSame(1.75, (float) $copiedVersion->options->firstWhere('option_key', 'A')->score_weight);
        $this->assertSame('STEM', $copiedVersion->media->first()->pivot->role);
        $this->assertSame(2, (int) $copiedVersion->media->first()->pivot->sequence);
        $this->assertSame($parallelAssignment->id, $copiedVersion->curriculumMappings->first()->teacher_subject_assignment_id);
        $this->assertSame($targetYear->id, $copiedVersion->curriculumMappings->first()->academic_year_id);
        $this->assertSame($targetSemester->id, $copiedVersion->curriculumMappings->first()->semester_id);
        $this->assertSame($targetYear->id, data_get($copiedVersion->metadata, 'copy_context.academic_year_id'));
        $this->assertSame($targetSemester->id, data_get($copiedVersion->metadata, 'copy_context.semester_id'));

        $source->update(['status' => 'PUBLISHED']);
        $bulkComponent = Livewire::test(QuestionBank::class)
            ->assertSee('Salin Mapel Soal')
            ->call('openBulkCopyModal')
            ->assertSet('showBulkCopyModal', true)
            ->assertSee('Penugasan / Kelas Sumber')
            ->assertSee('Penugasan Tujuan')
            ->assertSee('2025/2026 (GANJIL)')
            ->set('bulkCopySourceAssignmentId', $sourceAssignment->id)
            ->assertSee('Matematika · Kelas 4 · IV-B')
            ->assertSee('Matematika · Kelas 4 · IV-A')
            ->assertSee('Matematika · Kelas 4 · IV-C')
            ->assertViewHas('bulkCopyTargetAssignments', function ($rows) use ($sameRombelCurrentAssignment, $parallelAssignment, $parallelAssignmentC): bool {
                $expected = collect([$sameRombelCurrentAssignment->id, $parallelAssignment->id, $parallelAssignmentC->id])->map(fn ($id): string => (string) $id);
                $actual = collect($rows)->pluck('assignment.id')->map(fn ($id): string => (string) $id);
                return $actual->count() === 3 && $actual->diff($expected)->isEmpty();
            })
            ->set('bulkCopyTargetAssignmentIds', [$sameRombelCurrentAssignment->id, $parallelAssignment->id, $parallelAssignmentC->id])
            ->set('bulkCopyFilter', 'PUBLISHED')
            ->call('confirmBulkCopy')
            ->assertHasNoErrors()
            ->assertSet('showBulkCopyModal', false);

        $bulkCopies = Question::query()
            ->where('subject_id', $math->id)
            ->where('question_code', 'like', 'SALIN-%')
            ->where('id', '!=', $source->id)
            ->whereHas('currentVersion', fn ($query) => $query->where('metadata->copy_context->source_question_id', $source->id))
            ->get();
        $this->assertCount(3, $bulkCopies);
        foreach ($bulkCopies as $bulkCopied) {
            $bulkCopiedVersion = $bulkCopied->currentVersion()->with(['options', 'media'])->firstOrFail();
            $targetId = (string) data_get($bulkCopiedVersion->metadata, 'copy_context.teacher_subject_assignment_id');
            $this->assertContains($targetId, [(string) $sameRombelCurrentAssignment->id, (string) $parallelAssignment->id, (string) $parallelAssignmentC->id]);
            $this->assertSame($math->id, $bulkCopied->subject_id);
            $this->assertSame($grade4->id, $bulkCopied->grade_level_id);
            $this->assertSame('DRAFT', $bulkCopied->status);
            $this->assertSame('DRAFT', $bulkCopiedVersion->status);
            $this->assertSame('Berapakah 2 + 2?', $bulkCopiedVersion->stem);
            $this->assertSame(4.0, (float) $bulkCopiedVersion->default_points);
            $this->assertSame(['A', 'B'], $bulkCopiedVersion->options->pluck('option_key')->all());
            $this->assertTrue((bool) $bulkCopiedVersion->options->firstWhere('option_key', 'A')->is_correct);
            $this->assertSame(1.75, (float) $bulkCopiedVersion->options->firstWhere('option_key', 'A')->score_weight);
            $this->assertSame('STEM', $bulkCopiedVersion->media->first()->pivot->role);
            $this->assertSame('stimulus-bersama-01', data_get($bulkCopiedVersion->metadata, 'stimulus.id'));
        }

        // A cross-subject, cross-grade, or historical target is rejected again by the backend.
        foreach ([$grade5Assignment, $grade3Assignment, $otherSubjectAssignment, $sourceAssignment] as $invalidAssignment) {
            Livewire::test(QuestionBank::class)
                ->set('bulkCopySourceAssignmentId', $sourceAssignment->id)
                ->set('bulkCopyTargetAssignmentIds', [$invalidAssignment->id])
                ->call('confirmBulkCopy')
                ->assertHasErrors(['bulkCopyTargetAssignmentIds']);
        }

        foreach ([$grade5Assignment, $grade3Assignment, $otherSubjectAssignment, $foreignAssignment] as $invalidAssignment) {
            Livewire::test(QuestionBank::class)
                ->call('copyQuestion', $source->id)
                ->set('copyTargetSubjectId', $math->id)
                ->set('copyTargetGradeLevel', $grade4->id)
                ->set('copyTargetAssignmentId', $invalidAssignment->id)
                ->call('confirmCopyQuestion')
                ->assertHasErrors(['copyTargetAssignmentId']);
        }

        $this->assertSame(4, Question::query()->where('subject_id', $math->id)->where('grade_level_id', $grade4->id)->where('id', '!=', $source->id)->count());
    }

    public function test_copy_actions_render_inline_validation_and_portal_layouts_use_left_hamburger(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $questionView = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));
        $teacherLayout = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $studentLayout = file_get_contents(resource_path('views/layouts/student.blade.php'));

        foreach ([$component, $questionView, $teacherLayout, $studentLayout] as $source) {
            $this->assertIsString($source);
        }

        $this->assertStringNotContainsString('abort_unless($sourceRows->isNotEmpty(), 422', $component);
        $this->assertStringContainsString('$this->addError(', $component);
        $this->assertStringContainsString("@error('copyTargetAssignmentId')", $questionView);
        $copyModal = substr($questionView, strpos($questionView, '    <!-- Copy Question Modal -->'), strpos($questionView, '    <!-- Delete Confirmation Modal -->') - strpos($questionView, '    <!-- Copy Question Modal -->'));
        foreach (['copySourceAcademicYearId', 'copySourceSemester', 'copySourceSubjectId', 'copySourceGradeLevel', 'copySourceAssignmentId', 'copyTargetSubjectId', 'copyTargetGradeLevel', 'copyTargetAssignmentId'] as $field) {
            $this->assertStringContainsString($field, $copyModal);
        }
        $this->assertSame(8, substr_count($copyModal, '<select'));
        $this->assertStringNotContainsString('Tahun Ajaran Tujuan', $copyModal);
        $this->assertStringNotContainsString('Semester Tujuan', $copyModal);
        $this->assertStringContainsString('Periode Aktif:', $copyModal);
        $this->assertStringContainsString("@error('bulkCopySourceAssignmentId')", $questionView);
        $this->assertStringContainsString("@error('bulkCopyTargetAssignmentIds')", $questionView);
        $this->assertStringContainsString("'required', 'uuid'", $component);

        foreach ([$teacherLayout, $studentLayout] as $layout) {
            $this->assertStringContainsString('>☰</button>', $layout);
            $this->assertStringContainsString('aria-controls=', $layout);
            $this->assertStringNotContainsString('Minimize menu', $layout);
        }

        $this->assertGreaterThan(
            strpos($teacherLayout, '<header'),
            strpos($teacherLayout, 'id="teacher-sidebar-toggle"'),
            'Hamburger Guru harus berada di dalam topbar.'
        );
        $this->assertLessThan(
            strpos($studentLayout, '<a class="student-brand"'),
            strpos($studentLayout, 'id="student-sidebar-toggle"'),
            'Hamburger Siswa harus berada sebelum brand di sisi kiri topbar.'
        );
    }


    public function test_teacher_curriculum_and_question_form_use_educator_friendly_copy(): void
    {
        $curriculumView = file_get_contents(resource_path('views/livewire/teacher/portal-learning.blade.php'));
        $questionView = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($curriculumView);
        $this->assertIsString($questionView);
        $this->assertStringContainsString('Referensi Kurikulum Aktif Madrasah', $curriculumView);
        $this->assertStringContainsString('Aktif / Terdaftar', $curriculumView);
        $this->assertStringContainsString('Pemetaan CP / TP (Opsional)', $questionView);

        foreach (['verifikasi artefak', 'METADATA_VERIFIED', 'DITANGGUHKAN', 'authoring TP/ATP', 'checksum', 'provenance', 'registry'] as $internalTerm) {
            $this->assertStringNotContainsString(strtolower($internalTerm), strtolower($curriculumView));
            $this->assertStringNotContainsString(strtolower($internalTerm), strtolower($questionView));
        }

        $this->assertStringNotContainsString('source_verification_status', $curriculumView);
    }

    public function test_teacher_question_editor_exposes_safe_math_palette_for_stem_and_answer_options(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('fx Rumus', $view);
        $this->assertStringContainsString('Editor & Palet Rumus Matematika', $view);
        $this->assertStringContainsString('data-math-open="stem"', $view);
        $this->assertSame(8, substr_count($view, 'data-math-input-target="option'));
        $this->assertStringContainsString('Dasar & Operasi', $view);
        $this->assertStringContainsString('Pecahan, Pangkat & Akar', $view);
        $this->assertStringContainsString('Geometri & Trigonometri', $view);
        $this->assertStringContainsString('Kalkulus, Logaritma & Himpunan', $view);
        $this->assertStringContainsString('Live Preview', $view);
        $this->assertStringContainsString('Sisipkan ke Soal / Jawaban', $view);
        $this->assertStringContainsString('parseMath', $view);
        $this->assertStringContainsString('escapeMathText', $view);

        $safeMath = app(\App\Support\RichQuestionContent::class)->sanitize(
            '<p>x<sup>2</sup> + y<sub>1</sub> + a⁄b</p><script>alert(1)</script>'
        );

        $this->assertStringContainsString('<sup>2</sup>', $safeMath);
        $this->assertStringContainsString('<sub>1</sub>', $safeMath);
        $this->assertStringContainsString('a⁄b', $safeMath);
        $this->assertStringNotContainsString('<script', $safeMath);
        $this->assertStringNotContainsString('alert(1)', $safeMath);

        $studentView = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $this->assertIsString($studentView);
        $this->assertStringContainsString('new DOMParser()', $studentView);
        $this->assertStringContainsString("'sup'", $studentView);
        $this->assertStringContainsString("'sub'", $studentView);
        $this->assertStringContainsString('blockedTags', $studentView);
        $this->assertStringContainsString('#question-stem sup', $studentView);
        $this->assertStringContainsString('#question-stem sub', $studentView);
    }


    public function test_generated_akm_tka_docx_template_is_valid_and_readable_by_the_import_parser(): void
    {
        $response = app(DocxQuestionTemplate::class)->download();
        $path = $response->getFile()->getPathname();

        try {
            $archive = new ZipArchive();
            $this->assertTrue($archive->open($path) === true);
            $documentXml = $archive->getFromName('word/document.xml');
            $this->assertIsString($documentXml);
            foreach ([
                'Stimulus Bersama',
                '(PG)',
                '(PGK. Pilih Dua Jawaban Benar)',
                '(B/S- 3 Pernyataan)',
                'Pernyataan',
                'Benar',
                'Salah',
                '(MENJODOHKAN)',
                '(ISIAN SINGKAT)',
                '(URAIAN)',
                '☐',
                '☑',
            ] as $example) {
                $this->assertStringContainsString($example, $documentXml);
            }
            $archive->close();

            $parsed = app(DocxQuestionParser::class)->parse($path);
            $this->assertGreaterThanOrEqual(6, (int) ($parsed['total'] ?? 0));
            $types = array_column($parsed['questions'] ?? [], 'question_type');
            foreach (['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE_GROUP', 'MATCHING', 'SHORT_ANSWER', 'ESSAY'] as $type) {
                $this->assertContains($type, $types, 'Parser tidak mengenali contoh tipe ' . $type . '.');
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_import_word_scope_copy_uses_positive_assignment_wording(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertIsString($view);
        $this->assertStringNotContainsString('ditunda', strtolower($view));
        $this->assertStringContainsString('Soal yang diimpor langsung ditautkan ke Kelas & Mata Pelajaran aktif pada penugasan Anda.', $view);
    }

    public function test_short_answer_bank_snapshot_runner_payload_and_scoring_contract(): void
    {
        $bank = new QuestionBank();
        $bank->questionType = 'SHORT_ANSWER';
        $bank->acceptedAnswers = "Jakarta\nDKI Jakarta";

        $metadataMethod = new ReflectionMethod(QuestionBank::class, 'currentQuestionMetadata');
        $metadataMethod->setAccessible(true);
        $metadata = $metadataMethod->invoke($bank);

        $this->assertSame(['Jakarta', 'DKI Jakarta'], $metadata['accepted_answers']);

        $snapshot = new ExamQuestionSnapshot();
        $snapshot->metadata = [
            'question_type' => 'SHORT_ANSWER',
            'accepted_answers' => $metadata['accepted_answers'],
        ];
        $snapshot->snapshot_options = [];

        $answerController = app(ExamAnswerController::class);
        $payload = ['text' => "  DKI   Jakarta  "];
        $payloadMethod = new ReflectionMethod(ExamAnswerController::class, 'validatePayload');
        $payloadMethod->setAccessible(true);
        $arguments = [$snapshot, &$payload, 'ANSWERED'];
        $payloadMethod->invokeArgs($answerController, $arguments);
        $this->assertSame(['text' => 'DKI   Jakarta'], $payload);

        $scoring = app(ScoringService::class);
        $evaluateMethod = new ReflectionMethod(ScoringService::class, 'evaluateShortAnswer');
        $evaluateMethod->setAccessible(true);
        $this->assertTrue($evaluateMethod->invoke($scoring, $snapshot, ['text' => ' dKi   jAkArTa ']));
        $this->assertFalse($evaluateMethod->invoke($scoring, $snapshot, ['text' => 'Bandung']));

        $snapshotWithoutKey = new ExamQuestionSnapshot();
        $snapshotWithoutKey->metadata = ['question_type' => 'SHORT_ANSWER'];
        $snapshotWithoutKey->snapshot_options = [];
        $this->assertNull($evaluateMethod->invoke($scoring, $snapshotWithoutKey, ['text' => 'Jawaban bebas']));

        $runner = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $bankView = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));
        $this->assertIsString($runner);
        $this->assertIsString($bankView);
        $this->assertStringContainsString("input.addEventListener('input', () => queueSave(question, { text: input.value }))", $runner);
        $this->assertStringNotContainsString('unsupportedQuestionIds', $runner);
        $this->assertStringContainsString('Isian Singkat (dinilai otomatis)', $bankView);
        $this->assertStringContainsString('wire:model="acceptedAnswers"', $bankView);

        $snapshotBuilder = file_get_contents(app_path('Services/ExamSnapshotService.php'));
        $attemptController = file_get_contents(app_path('Http/Controllers/Api/V1/ExamAttemptController.php'));
        $answerControllerSource = file_get_contents(app_path('Http/Controllers/Api/V1/ExamAnswerController.php'));
        $scoringSource = file_get_contents(app_path('Services/ScoringService.php'));
        $routes = file_get_contents(base_path('routes/api.php'));
        $this->assertStringContainsString("'metadata' => array_merge(\$versionMetadata,", $snapshotBuilder);
        $this->assertStringContainsString("'SHORT_ANSWER',", $snapshotBuilder);
        $this->assertStringContainsString("\$versionMetadata['accepted_answers'] = \$acceptedAnswers;", $snapshotBuilder);
        $this->assertStringContainsString("unset(\$metadata['accepted_answers'])", $attemptController);
        $this->assertStringContainsString("case 'SHORT_ANSWER':", $answerControllerSource);
        $this->assertStringContainsString('$awardedScore = $shortAnswerResult ? $maxScore : 0;', $scoringSource);
        $this->assertStringContainsString('/attempts/{attempt}/submit', $routes);
        $this->assertStringContainsString('/attempts/{attempt}/answers/{snapshot}', $routes);
    }


    public function test_question_bank_edit_accepts_two_decimal_points_and_keeps_all_editor_controls_reachable(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($component);
        $this->assertIsString($view);
        $this->assertStringContainsString("'defaultPoints' => 'required|numeric|min:0.01|decimal:0,2'", $component);
        $this->assertStringContainsString('wire:model="defaultPoints" type="number" min="0.01" step="0.01"', $view);

        $validator = \Illuminate\Support\Facades\Validator::make(
            ['points' => 2.86],
            ['points' => 'required|numeric|min:0.01|decimal:0,2']
        );
        $this->assertTrue($validator->passes(), 'Imported DOCX points such as 2.86 must pass backend validation.');

        $this->assertStringContainsString('flex flex-wrap items-center gap-1.5 w-full', $view);
        foreach (['B', 'I', 'U', 'S', 'Rata kiri', 'Tengah', 'Rata kanan', 'Daftar', 'RTL Arab', 'fx Rumus', 'Tabel 2×2', 'Insert Gambar'] as $control) {
            $this->assertStringContainsString($control, $view);
        }
        foreach ([
            'data-editor-command="bold"',
            'data-editor-command="italic"',
            'data-editor-command="underline"',
            'data-editor-command="strikeThrough"',
            'data-editor-direction="rtl"',
            'data-editor-insert-table',
            'data-math-insert',
            'data-editor-insert-image',
            'document.execCommand',
            "syncField.dispatchEvent(new Event('input'",
        ] as $editorContract) {
            $this->assertStringContainsString($editorContract, $view);
        }
        $this->assertStringNotContainsString('MutationObserver', $view);
        $this->assertStringNotContainsString('initializeEditor', $view);
        $this->assertStringContainsString('host.dataset.questionBankEditorEventsBound', $view);
        $this->assertStringContainsString("document.addEventListener('click'", $view);
        $this->assertStringContainsString("document.addEventListener('input'", $view);
        $this->assertStringContainsString("document.addEventListener('change'", $view);
        $this->assertStringContainsString("document.addEventListener('paste'", $view);
        $this->assertStringContainsString("document.addEventListener('drop'", $view);
    }

    public function test_teacher_can_open_and_update_imported_question_with_286_decimal_points(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $viewPermission = Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $managePermission = Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $role->permissions()->attach([$viewPermission->id, $managePermission->id]);
        $user->roles()->attach($role->id);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900091',
            'employee_identifier' => '3174010101900091',
            'full_name' => 'Guru Uji Poin Desimal',
        ]);

        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create(['academic_year_id' => $year->id, 'term' => 'GANJIL', 'is_active' => true]);
        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 4', 'level' => 4]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-A',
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

        $question = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'DOCX-POINT-286-TEST',
            'status' => 'DRAFT',
            'subject_id' => $subject->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $version = QuestionVersion::create([
            'question_id' => $question->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 1 + 1?',
            'default_points' => 2.86,
            'metadata' => ['curriculum_mapping' => ['teacher_subject_assignment_id' => $assignment->id]],
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $user->id,
        ]);
        foreach ([['A', 'Dua', true], ['B', 'Tiga', false]] as $index => [$key, $content, $correct]) {
            QuestionOption::create([
                'question_version_id' => $version->id,
                'option_key' => $key,
                'content' => $content,
                'is_correct' => $correct,
                'sequence' => $index + 1,
                'score_weight' => $correct ? 1 : 0,
            ]);
        }

        $this->actingAs($user);
        Livewire::test(QuestionBank::class)
            ->call('openEditModal', $question->id)
            ->assertSet('showModal', true)
            ->assertSet('defaultPoints', 2.86)
            ->set('defaultPoints', '2.86')
            ->call('saveQuestion')
            ->assertHasNoErrors()
            ->assertSet('showModal', false);

        $this->assertSame(2.86, (float) $version->fresh()->default_points);
    }


    public function test_question_bank_actions_are_non_submitting_and_publication_failures_are_user_facing(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($component);
        $this->assertIsString($view);
        $publishMethod = substr(
            $component,
            strpos($component, 'public function publishQuestion('),
            strpos($component, 'public function copyQuestion(') - strpos($component, 'public function publishQuestion(')
        );

        $this->assertStringContainsString('catch (HttpExceptionInterface $exception)', $publishMethod);
        $this->assertStringContainsString('$exception->getStatusCode() !== 422', $publishMethod);
        $this->assertStringContainsString("session()->flash(\n                'warning'", $publishMethod);
        $this->assertStringContainsString("session()->has('warning')", $view);

        foreach ([
            'publishQuestion',
            'copyQuestion',
            'openEditModal',
            'confirmDeleteQuestion',
        ] as $action) {
            $this->assertStringContainsString(
                '<button type="button" wire:click="' . $action . '(',
                $view,
                "Aksi {$action} harus berupa tombol non-submit."
            );
        }

        $this->assertStringContainsString('step="0.01"', $view);
        $this->assertStringContainsString('grid grid-cols-6 gap-1.5 sm:grid-cols-8', $view);
        $this->assertStringContainsString('fixed inset-0 z-[70]', $view);
        $this->assertStringContainsString('max-h-[85vh] w-full max-w-xl overflow-y-auto', $view);
        $this->assertStringContainsString('inline-flex h-9 items-center justify-center rounded-lg border', $view);
        foreach (['RTL Arab', 'fx Rumus', 'Tabel 2×2', 'Insert Gambar'] as $toolbarControl) {
            $this->assertStringContainsString($toolbarControl, $view);
        }
    }

}
