<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Services\Questions\CurriculumAutoMappingResolver;
use App\Services\TeacherPortal\TeacherPortalDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class QuestionBankCurriculumMappingFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        auth()->forgetGuards();
        parent::tearDown();
    }

    private function actingTeacher(bool $canManageCurriculum): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasPermission')
            ->with('curriculum.manage')
            ->andReturn($canManageCurriculum);

        auth()->setUser($user);

        return $user;
    }

    private function assignment(string $id, string $subjectId): TeacherSubjectAssignment
    {
        $assignment = new TeacherSubjectAssignment();
        $assignment->forceFill(['id' => $id, 'subject_id' => $subjectId]);

        return $assignment;
    }

    private function provideAssignments(array $assignments): void
    {
        $service = Mockery::mock(TeacherPortalDataService::class);
        $service->shouldReceive('assignmentOptions')
            ->with(auth()->user())
            ->andReturn($assignments);
        $this->app->instance(TeacherPortalDataService::class, $service);
    }

    private function provideResolver(TeacherSubjectAssignment $assignment, array $resolved): void
    {
        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        $resolver->shouldReceive('resolveValidated')
            ->with($assignment, '')
            ->andReturn($resolved);
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);
    }

    public function test_question_bank_uses_same_teacher_outcome_options_for_each_selected_subject(): void
    {
        $this->actingTeacher(true);
        $first = $this->assignment('assignment-matematika', 'subject-matematika');
        $second = $this->assignment('assignment-ipas', 'subject-ipas');
        $this->provideAssignments([
            ['assignment' => $first],
            ['assignment' => $second],
        ]);

        $secondOptions = [
            'cp_options' => [['id' => 'cp-ipas', 'label' => 'CP IPAS']],
            'outcome_options' => [[
                'id' => 'tp-ipas',
                'parent_cp_id' => 'cp-ipas',
                'origin' => 'TEACHER_AUTHORED',
                'status' => 'PUBLISHED',
                'label' => 'TP IPAS (TP/ATP guru; PUBLISHED)',
            ]],
        ];
        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        $resolver->shouldReceive('availableOptionsForAssignment')
            ->times(3)
            ->with($second)
            ->andReturn($secondOptions);
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-ipas';
        $choicesMethod = new \ReflectionMethod($component, 'curriculumChoicesForSelectedAssignment');
        $choices = $choicesMethod->invoke($component);

        $this->assertSame($secondOptions, $choices);
        $component->updatedSelectedCpIds(['cp-ipas']);
        $component->updatedSelectedOutcomeIds(['tp-ipas']);
        $this->assertSame(['cp-ipas'], $component->selectedCpIds);
        $this->assertSame(['tp-ipas'], $component->selectedOutcomeIds);
    }


    public function test_bank_soal_accepts_local_draft_cp_and_tp_atp_options_for_the_active_assignment(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-local', 'subject-local');
        $this->provideAssignments([['assignment' => $assignment]]);

        $localOptions = [
            'cp_options' => [['id' => 'cp-local', 'label' => 'CP Lokal tanpa checksum', 'status' => 'DRAFT']],
            'outcome_options' => [[
                'id' => 'atp-local',
                'parent_cp_id' => 'cp-local',
                'label' => 'ATP Lokal belum terpublikasi (ATP)',
                'status' => 'DRAFT',
            ]],
        ];
        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        $resolver->shouldReceive('availableOptionsForAssignment')
            ->times(2)
            ->with($assignment)
            ->andReturn($localOptions);
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-local';
        $component->updatedSelectedCpIds(['cp-local']);
        $component->updatedSelectedOutcomeIds(['atp-local']);

        $this->assertSame(['cp-local'], $component->selectedCpIds);
        $this->assertSame(['atp-local'], $component->selectedOutcomeIds);
    }

    public function test_create_without_curriculum_master_keeps_mapping_empty_and_optional(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-1', 'subject-1');
        $this->provideAssignments([['assignment' => $assignment]]);
        $this->provideResolver($assignment, ['cp_ids' => [], 'outcome_ids' => []]);
        Gate::shouldReceive('authorize')->once()->with('create', Question::class);

        $component = new QuestionBank();
        $component->openCreateModal();

        $this->assertTrue($component->showModal);
        $this->assertSame('assignment-1', $component->selectedAssignmentId);
        $this->assertSame([], $component->selectedCpIds);
        $this->assertSame([], $component->selectedOutcomeIds);
    }

    public function test_create_initializes_verified_cp_and_tp_defaults_for_active_assignment(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-1', 'subject-1');
        $this->provideAssignments([['assignment' => $assignment]]);
        $this->provideResolver($assignment, ['cp_ids' => ['cp-1'], 'outcome_ids' => ['tp-1']]);
        Gate::shouldReceive('authorize')->once()->with('create', Question::class);

        $component = new QuestionBank();
        $component->openCreateModal();

        $this->assertSame(['cp-1'], $component->selectedCpIds);
        $this->assertSame(['tp-1'], $component->selectedOutcomeIds);
    }

    public function test_edit_draft_preserves_existing_manual_curriculum_mapping(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-1', 'subject-1');
        $this->provideAssignments([['assignment' => $assignment]]);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-1';
        $component->selectedSubjectId = 'subject-1';
        $component->selectedCpIds = ['legacy-cp'];
        $component->selectedOutcomeIds = ['legacy-tp'];
        $component->curriculumSelectionManuallyChanged = true;

        $method = new \ReflectionMethod($component, 'initializeCurriculumSelectionForAssignment');
        $method->setAccessible(true);
        $method->invoke($component);

        $this->assertSame(['legacy-cp'], $component->selectedCpIds);
        $this->assertSame(['legacy-tp'], $component->selectedOutcomeIds);
    }

    public function test_changing_assignment_clears_old_mapping_and_resolves_new_assignment(): void
    {
        $this->actingTeacher(true);
        $first = $this->assignment('assignment-1', 'subject-1');
        $second = $this->assignment('assignment-2', 'subject-2');
        $this->provideAssignments([['assignment' => $first], ['assignment' => $second]]);
        $this->provideResolver($second, ['cp_ids' => ['cp-2'], 'outcome_ids' => ['tp-2']]);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-1';
        $component->selectedCpIds = ['cp-1'];
        $component->selectedOutcomeIds = ['tp-1'];

        $component->updatedSelectedAssignmentId('assignment-2');

        $this->assertSame('subject-2', $component->selectedSubjectId);
        $this->assertSame(['cp-2'], $component->selectedCpIds);
        $this->assertSame(['tp-2'], $component->selectedOutcomeIds);
        $this->assertNotContains('tp-1', $component->selectedOutcomeIds);
        $this->assertFalse($component->curriculumSelectionManuallyChanged);
    }

    public function test_changing_cp_selection_filters_tp_to_selected_parent_cp(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-1', 'subject-1');
        $this->provideAssignments([['assignment' => $assignment]]);

        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        $resolver->shouldReceive('availableOptionsForAssignment')
            ->once()
            ->with($assignment)
            ->andReturn([
                'cp_options' => [
                    ['id' => 'cp-1', 'label' => 'CP Matematika'],
                    ['id' => 'cp-2', 'label' => 'CP IPAS'],
                ],
                'outcome_options' => [
                    ['id' => 'tp-1', 'label' => 'TP Matematika', 'parent_cp_id' => 'cp-1'],
                    ['id' => 'tp-2', 'label' => 'TP IPAS', 'parent_cp_id' => 'cp-2'],
                ],
            ]);
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-1';
        $component->selectedCpIds = ['cp-1', 'cp-2'];
        $component->selectedOutcomeIds = ['tp-1', 'tp-2'];

        $component->updatedSelectedCpIds(['cp-1']);

        $this->assertSame(['cp-1'], $component->selectedCpIds);
        $this->assertSame(['tp-1'], $component->selectedOutcomeIds);
    }

    public function test_removing_selected_cp_clears_selected_tp_options(): void
    {
        $this->actingTeacher(true);
        $assignment = $this->assignment('assignment-1', 'subject-1');
        $this->provideAssignments([['assignment' => $assignment]]);

        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        $resolver->shouldReceive('availableOptionsForAssignment')
            ->once()
            ->with($assignment)
            ->andReturn([
                'cp_options' => [['id' => 'cp-1', 'label' => 'CP Matematika']],
                'outcome_options' => [[
                    'id' => 'tp-1',
                    'label' => 'TP Matematika',
                    'parent_cp_id' => 'cp-1',
                ]],
            ]);
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);

        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-1';
        $component->selectedCpIds = ['cp-1'];
        $component->selectedOutcomeIds = ['tp-1'];

        $component->updatedSelectedCpIds([]);

        $this->assertSame([], $component->selectedCpIds);
        $this->assertSame([], $component->selectedOutcomeIds);
        $this->assertTrue($component->curriculumSelectionManuallyChanged);
    }

    public function test_question_bank_renders_read_only_curriculum_options_without_curriculum_manage(): void
    {
        $componentSource = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $viewSource = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertStringContainsString(
            '$curriculumChoices = $selectedAssignment',
            $componentSource,
            'Question managers must be able to load assignment-scoped options independently of curriculum.manage.'
        );
        $this->assertStringNotContainsString(
            '$selectedAssignment && $canManageCurriculum',
            $componentSource
        );
        $this->assertStringContainsString('@disabled(!$canManageCurriculum)', $viewSource);
        $this->assertStringContainsString('Mengubah atau menyimpan pemetaan memerlukan permission curriculum.manage.', $viewSource);
    }

    public function test_teacher_without_curriculum_permission_cannot_submit_cp_selection(): void
    {
        $this->actingTeacher(false);
        $component = new QuestionBank();
        $component->selectedAssignmentId = 'assignment-1';

        try {
            $component->updatedSelectedCpIds(['forged-cp']);
            $this->fail('Expected curriculum.manage authorization to reject the selection.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_real_livewire_create_save_edit_and_cross_subject_assignment_fails_closed_for_unverified_package(): void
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

        $teacher = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permissions = collect([
            ['question.view', 'Lihat Bank Soal'],
            ['question.manage', 'Kelola Bank Soal'],
            ['curriculum.manage', 'Kelola Pemetaan Kurikulum'],
        ])->map(fn (array $permission) => Permission::create([
            'name' => $permission[0],
            'label' => $permission[1],
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());
        $teacher->roles()->attach($role->id);

        TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900191',
            'employee_identifier' => '3174010101900191',
            'full_name' => 'Guru Uji Integrasi CP TP',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'name' => 'Kelas 4',
            'level' => 4,
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subjectA = Subject::factory()->create(['name' => 'Matematika', 'code' => 'MAT']);
        $subjectB = Subject::factory()->create(['name' => 'IPAS', 'code' => 'IPAS']);
        $rombelA = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-A',
        ]);
        $rombelB = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-B',
        ]);

        $assignmentA = TeacherSubjectAssignment::create([
            'teacher_profile_id' => TeacherProfile::query()->where('user_id', $teacher->id)->firstOrFail()->id,
            'subject_id' => $subjectA->id,
            'rombel_id' => $rombelA->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $teacher->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
            'curriculum_context_snapshot' => ['phase' => ['code' => 'B'], 'grade' => ['level' => 4]],
        ]);
        $assignmentB = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $assignmentA->teacher_profile_id,
            'subject_id' => $subjectB->id,
            'rombel_id' => $rombelB->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $teacher->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
            'curriculum_context_snapshot' => ['phase' => ['code' => 'B'], 'grade' => ['level' => 4]],
        ]);

        $this->actingAs($teacher);
        $component = Livewire::test(QuestionBank::class)
            ->call('openCreateModal')
            ->set('selectedAssignmentId', $assignmentA->id)
            ->assertSet('selectedSubjectId', $subjectA->id)
            ->assertViewHas('cpOptions', fn ($options) => $options->isEmpty())
            ->assertViewHas('outcomes', fn ($options) => $options->isEmpty())
            ->assertSee('Master CP/TP/ATP yang terverifikasi')
            ->set('questionCode', 'INTEGRATION-UNVERIFIED-PACKAGE')
            ->set('questionType', 'MULTIPLE_CHOICE')
            ->set('stem', 'Hitung hasil penjumlahan dua bilangan.')
            ->set('optionA', 'Empat')
            ->set('optionB', 'Lima')
            ->set('correctOption', 'A')
            ->call('createQuestion')
            ->assertHasNoErrors();

        $question = Question::query()->where('question_code', 'INTEGRATION-UNVERIFIED-PACKAGE')->firstOrFail();
        $this->assertSame($subjectA->id, $question->subject_id);
        $versionA = $question->currentVersion()->firstOrFail();
        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'question_version_id' => $versionA->id,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'question_version_id' => $versionA->id,
        ]);

        // Edit and switch to another subject: no unsupported CP/TP may leak
        // between assignments or be persisted as a fabricated mapping.
        $component->call('openEditModal', $question->id)
            ->assertSet('showModal', true)
            ->assertSet('selectedAssignmentId', $assignmentA->id)
            ->assertSet('selectedCpIds', [])
            ->assertSet('selectedOutcomeIds', [])
            ->assertViewHas('cpOptions', fn ($options) => $options->isEmpty())
            ->set('selectedAssignmentId', $assignmentB->id)
            ->assertSet('selectedSubjectId', $subjectB->id)
            ->assertSet('selectedCpIds', [])
            ->assertSet('selectedOutcomeIds', [])
            ->set('stem', 'Soal setelah berpindah penugasan.')
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $question->refresh();
        $this->assertSame($subjectB->id, $question->subject_id);
        $versionB = $question->currentVersion()->firstOrFail();
        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'question_version_id' => $versionB->id,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'question_version_id' => $versionB->id,
        ]);

        // Editing a published question still creates a new draft version while
        // preserving the published version and its empty curriculum mappings.
        $versionB->update(['status' => 'PUBLISHED']);
        $question->update(['status' => 'PUBLISHED']);
        $component->call('openEditModal', $question->id)
            ->assertSet('editingQuestionVersionStatus', 'PUBLISHED')
            ->assertSet('selectedAssignmentId', $assignmentB->id)
            ->set('stem', 'Soal revisi pada versi baru.')
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $question->refresh();
        $newDraftVersion = $question->currentVersion()->firstOrFail();
        $this->assertNotSame($versionB->id, $newDraftVersion->id);
        $this->assertSame('DRAFT', $newDraftVersion->status);
        $this->assertSame('PUBLISHED', $versionB->fresh()->status);
        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'question_version_id' => $newDraftVersion->id,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'question_version_id' => $newDraftVersion->id,
        ]);

        $component->call('publishQuestion', $question->id, false)->assertHasNoErrors();
        $this->assertSame('PUBLISHED', $newDraftVersion->fresh()->status);

        // A user without curriculum permission cannot submit forged selections.
        $role->permissions()->detach($permissions->firstWhere('name', 'curriculum.manage')->id);
        $teacher->unsetRelation('roles');
        $component->call('openEditModal', $question->id)
            ->set('selectedCpIds', ['forged-cp'])
            ->assertStatus(403);
    }

}
