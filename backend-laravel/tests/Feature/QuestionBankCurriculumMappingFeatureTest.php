<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\CurriculumReferenceSource;
use App\Models\GradeLevel;
use App\Models\LearningOutcomeStructureMapping;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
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
        $resolver->shouldReceive('validatedOptionsForAssignment')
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
        $resolver->shouldReceive('validatedOptionsForAssignment')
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

    /**
     * Creates a deliberately synthetic, test-only artifact. Its digest proves
     * checksum-path behavior only; it is not a government curriculum artifact.
     */
    private function seedSyntheticVerifiedMasterOutcomes(Tenant $tenant, Subject $subjectA, Subject $subjectB, int $gradeLevel): array
    {
        $payload = json_encode([
            'fixture' => 'NISKALA-CBT synthetic checksum fixture; NOT an official government artifact',
            'subjects' => [$subjectA->code, $subjectB->code],
            'grade' => $gradeLevel,
            'phase' => 'B',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $payload);

        $source = CurriculumReferenceSource::create([
            'tenant_id' => $tenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'TEST-ONLY-CHECKSUM-FIXTURE',
            'title' => 'Synthetic test fixture — NOT government curriculum provenance',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test-fixture:synthetic-only',
            'checksum_sha256' => $checksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);

        $curriculum = MultiCurriculum::create([
            'tenant_id' => $tenant->id,
            'code' => 'TEST-MI-CURRICULUM',
            'name' => 'Synthetic test curriculum',
            'status' => 'ACTIVE',
        ]);
        $version = MultiCurriculumVersion::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'TEST-1',
            'title' => 'Synthetic test version',
            'effective_year' => 2026,
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $phase = MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'node_type' => 'PHASE',
            'code' => 'B',
            'title' => 'Fase B (test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'parent_id' => $phase->id,
            'node_type' => 'GRADE_LEVEL',
            'code' => 'MI_'.$gradeLevel,
            'title' => 'Kelas '.$gradeLevel.' (test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);

        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);

        $frameworkNodes = [];
        foreach ([
            'PANCA_CINTA' => 'PANCA_CINTA',
            'PM_PRINCIPLE' => 'PM_PRINCIPLE',
            'DIMENSI_PROFIL_LULUSAN' => 'DIMENSI_PROFIL_LULUSAN',
        ] as $role => $nodeType) {
            $frameworkNodes[$role] = MultiCurriculumStructure::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phase->id,
                'node_type' => $nodeType,
                'code' => 'TEST-'.$role,
                'title' => 'Synthetic '.$role.' (test fixture)',
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'is_official' => true,
                'is_editable' => false,
            ]);
        }

        $subjectNodes = [];
        $cpIds = [];
        $tpIds = [];
        foreach ([$subjectA, $subjectB] as $subject) {
            $subjectNode = MultiCurriculumStructure::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phase->id,
                'node_type' => 'SUBJECT',
                'code' => $subject->code,
                'title' => $subject->name.' (test fixture)',
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'is_official' => true,
                'is_editable' => false,
            ]);
            $subjectNodes[$subject->id] = $subjectNode;

            $cp = MultiLearningOutcome::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'multi_curriculum_structure_id' => $subjectNode->id,
                'code' => 'CP-TEST-'.$subject->code,
                'outcome_type' => 'CP',
                'description' => 'Synthetic CP for '.$subject->name,
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'source_checksum' => $checksum,
                'is_official' => true,
                'is_editable' => false,
            ]);
            $cpIds[$subject->id] = $cp->id;

            $tp = TenantLearningOutcome::create([
                'tenant_id' => $tenant->id,
                'tenant_curriculum_registration_id' => null,
                'multi_curriculum_version_id' => $version->id,
                'curriculum_owner_id' => $tenant->id,
                'subject_id' => $subject->id,
                'multi_curriculum_structure_id' => $subjectNode->id,
                'teacher_subject_assignment_id' => null,
                'academic_year_id' => null,
                'semester_id' => null,
                'parent_cp_id' => $cp->id,
                'parent_tp_id' => null,
                'outcome_type' => 'TP',
                'code' => 'TP-TEST-'.$subject->code,
                'title' => 'Synthetic TP '.$subject->name,
                'description' => 'Synthetic TP scoped to subject, class and phase',
                'sequence_number' => 1,
                'is_current' => true,
                'status' => 'PUBLISHED',
                'author_user_id' => null,
                'metadata' => [
                    'fixture_only' => true,
                    'not_government_artifact' => true,
                    'grade_level' => 'MI_'.$gradeLevel,
                    'phase_code' => 'B',
                ],
            ]);
            $tpIds[$subject->id] = $tp->id;
        }

        return compact('version', 'registration', 'subjectNodes', 'frameworkNodes', 'cpIds', 'tpIds');
    }

    /**
     * The mapping service requires assignment-bound rows with official KBC
     * structure mappings. These projections reference the nullable master TP.
     */
    private function seedAssignmentOutcomeProjection(
        Tenant $tenant,
        TeacherSubjectAssignment $assignment,
        Subject $subject,
        User $teacher,
        array $fixture
    ): string {
        $projection = TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['version']->id,
            'curriculum_owner_id' => $fixture['registration']->curriculum_owner_id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $fixture['subjectNodes'][$subject->id]->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'semester_id' => $assignment->semester_id,
            'parent_cp_id' => $fixture['cpIds'][$subject->id],
            'parent_tp_id' => null,
            'outcome_type' => 'TP',
            'code' => 'TP-PROJECTION-'.$subject->code.'-'.$assignment->id,
            'title' => 'Assignment projection for '.$subject->name,
            'description' => 'Assignment-bound projection of synthetic nullable master TP',
            'sequence_number' => 1,
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $teacher->id,
            'metadata' => [
                'fixture_only' => true,
                'not_government_artifact' => true,
                'master_outcome_id' => $fixture['tpIds'][$subject->id],
                'grade_level' => 'MI_4',
                'phase_code' => 'B',
            ],
        ]);

        foreach ($fixture['frameworkNodes'] as $role => $node) {
            LearningOutcomeStructureMapping::create([
                'tenant_id' => $tenant->id,
                'tenant_learning_outcome_id' => $projection->id,
                'teacher_subject_assignment_id' => $assignment->id,
                'tenant_curriculum_registration_id' => $fixture['registration']->id,
                'multi_curriculum_version_id' => $fixture['version']->id,
                'curriculum_owner_id' => $fixture['registration']->curriculum_owner_id,
                'multi_curriculum_structure_id' => $node->id,
                'mapping_role' => $role,
                'weight' => 1,
                'created_by' => $teacher->id,
                'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
            ]);
        }

        return (string) $projection->id;
    }

    public function test_real_livewire_create_save_edit_and_cross_subject_assignment_uses_real_resolver_and_empty_state(): void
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

        $profile = TeacherProfile::create([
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
        $subjectC = Subject::factory()->create(['name' => 'Bahasa Inggris', 'code' => 'ENG']);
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
        $rombelC = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-C',
        ]);
        $fixture = $this->seedSyntheticVerifiedMasterOutcomes($tenant, $subjectA, $subjectB, 4);

        $makeAssignment = function (Subject $subject, Rombel $rombel) use ($profile, $year, $semester, $teacher, $fixture): TeacherSubjectAssignment {
            $subjectNode = $fixture['subjectNodes'][$subject->id] ?? null;
            $subjectSnapshot = $subjectNode ? ['official_structure_id' => $subjectNode->id] : [];

            return TeacherSubjectAssignment::create([
                'teacher_profile_id' => $profile->id,
                'subject_id' => $subject->id,
                'rombel_id' => $rombel->id,
                'academic_year_id' => $year->id,
                'semester_id' => $semester->id,
                'status' => 'ACTIVE',
                'starts_at' => now()->subDay()->toDateString(),
                'ends_at' => now()->addMonth()->toDateString(),
                'created_by' => $teacher->id,
                'tenant_curriculum_registration_id' => $fixture['registration']->id,
                'multi_curriculum_version_id' => $fixture['version']->id,
                'curriculum_owner_id' => $fixture['registration']->curriculum_owner_id,
                'curriculum_context_snapshot' => [
                    'phase' => ['code' => 'B'],
                    'grade' => ['level' => 4],
                    'curriculum_version_id' => $fixture['version']->id,
                    'curriculum_owner_id' => $fixture['registration']->curriculum_owner_id,
                    'subject' => $subjectSnapshot,
                ],
            ]);
        };
        $assignmentA = $makeAssignment($subjectA, $rombelA);
        $assignmentB = $makeAssignment($subjectB, $rombelB);
        $assignmentC = $makeAssignment($subjectC, $rombelC);
        $projectionA = $this->seedAssignmentOutcomeProjection($tenant, $assignmentA, $subjectA, $teacher, $fixture);
        $projectionB = $this->seedAssignmentOutcomeProjection($tenant, $assignmentB, $subjectB, $teacher, $fixture);

        $this->actingAs($teacher);
        $component = Livewire::test(QuestionBank::class)
            ->call('openCreateModal')
            ->set('selectedAssignmentId', $assignmentA->id)
            ->assertSet('selectedSubjectId', $subjectA->id)
            ->assertViewHas('cpOptions', fn ($options) => $options->pluck('id')->contains($fixture['cpIds'][$subjectA->id]))
            ->assertViewHas('outcomes', fn ($options) => $options->pluck('id')->contains($projectionA))
            ->assertSeeHtml('data-testid="cp-dropdown"')
            ->assertSeeHtml('data-testid="cp-option-'.$fixture['cpIds'][$subjectA->id].'"')
            ->set('selectedCpIds', [$fixture['cpIds'][$subjectA->id]])
            ->assertSeeHtml('data-testid="tp-dropdown"')
            ->assertSeeHtml('data-testid="tp-option-'.$projectionA.'"')
            ->set('selectedOutcomeIds', [$projectionA])
            ->set('questionCode', 'INTEGRATION-CP-TP-CROSS-SUBJECT')
            ->set('questionType', 'MULTIPLE_CHOICE')
            ->set('stem', 'Hitung hasil penjumlahan dua bilangan.')
            ->set('optionA', 'Empat')
            ->set('optionB', 'Lima')
            ->set('correctOption', 'A')
            ->call('createQuestion')
            ->assertHasNoErrors();

        $question = Question::query()->where('question_code', 'INTEGRATION-CP-TP-CROSS-SUBJECT')->firstOrFail();
        $this->assertSame($subjectA->id, $question->subject_id);
        $version = $question->currentVersion()->firstOrFail();
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $version->id,
            'multi_learning_outcome_id' => $fixture['cpIds'][$subjectA->id],
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $version->id,
            'tenant_learning_outcome_id' => $projectionA,
        ]);

        // Edit rehydrates the persisted mapping, then switching assignments
        // resets it to the independently scoped IPAS master pair.
        $component->call('openEditModal', $question->id)
            ->assertSet('showModal', true)
            ->assertSet('editingQuestionId', $question->id)
            ->assertSet('selectedAssignmentId', $assignmentA->id)
            ->assertSet('selectedCpIds', [$fixture['cpIds'][$subjectA->id]])
            ->assertSet('selectedOutcomeIds', [$projectionA])
            ->assertSeeHtml('data-testid="cp-option-'.$fixture['cpIds'][$subjectA->id].'"')
            ->assertSeeHtml('data-testid="tp-option-'.$projectionA.'"')
            ->assertSeeHtml('checked');

        $component->set('selectedAssignmentId', $assignmentB->id)
            ->assertSet('selectedSubjectId', $subjectB->id)
            ->assertSet('selectedCpIds', [$fixture['cpIds'][$subjectB->id]])
            ->assertSet('selectedOutcomeIds', [$projectionB])
            ->set('stem', 'Soal setelah berpindah penugasan.')
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $question->refresh();
        $this->assertSame($subjectB->id, $question->subject_id);
        $editedVersion = $question->currentVersion()->firstOrFail();
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $editedVersion->id,
            'multi_learning_outcome_id' => $fixture['cpIds'][$subjectB->id],
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $editedVersion->id,
            'tenant_learning_outcome_id' => $projectionB,
        ]);

        // Editing a published question creates a new DRAFT version and copies
        // its curriculum mappings without mutating the published version.
        $publishedVersion = $editedVersion;
        $publishedCurriculumMappingsBefore = $publishedVersion->curriculumMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();
        $publishedOutcomeMappingsBefore = $publishedVersion->tenantOutcomeMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();
        $publishedStructureMappingsBefore = $publishedVersion->structureMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();
        $publishedVersion->update(['status' => 'PUBLISHED']);
        $question->update(['status' => 'PUBLISHED']);

        $component->call('openEditModal', $question->id)
            ->assertSet('editingQuestionVersionStatus', 'PUBLISHED')
            ->assertSet('selectedAssignmentId', $assignmentB->id)
            ->set('stem', 'Soal revisi pada versi baru.')
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $question->refresh();
        $newDraftVersion = $question->currentVersion()->firstOrFail();
        $this->assertNotSame($publishedVersion->id, $newDraftVersion->id);
        $this->assertSame('DRAFT', $newDraftVersion->status);
        $this->assertSame('PUBLISHED', $publishedVersion->fresh()->status);
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $newDraftVersion->id,
            'multi_learning_outcome_id' => $fixture['cpIds'][$subjectA->id],
        ]);
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $newDraftVersion->id,
            'multi_learning_outcome_id' => $fixture['cpIds'][$subjectB->id],
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $newDraftVersion->id,
            'tenant_learning_outcome_id' => $projectionA,
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $newDraftVersion->id,
            'tenant_learning_outcome_id' => $projectionB,
        ]);
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $publishedVersion->id,
            'multi_learning_outcome_id' => $fixture['cpIds'][$subjectB->id],
        ]);

        $draftCurriculumMappingsBeforePublish = $newDraftVersion->curriculumMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();
        $draftOutcomeMappingsBeforePublish = $newDraftVersion->tenantOutcomeMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();
        $draftStructureMappingsBeforePublish = $newDraftVersion->structureMappings()
            ->get()->map(fn ($mapping) => $mapping->getAttributes())->all();

        $component->call('publishQuestion', $question->id, false)->assertHasNoErrors();

        $question->refresh();
        $newPublishedVersion = $question->currentVersion()->firstOrFail();
        $this->assertSame($newDraftVersion->id, $newPublishedVersion->id);
        $this->assertSame('PUBLISHED', $newPublishedVersion->status);
        $this->assertSame('PUBLISHED', $publishedVersion->fresh()->status);
        $this->assertFalse((bool) $publishedVersion->fresh()->is_current);
        $this->assertSame(
            $publishedCurriculumMappingsBefore,
            $publishedVersion->fresh()->curriculumMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );
        $this->assertSame(
            $publishedOutcomeMappingsBefore,
            $publishedVersion->fresh()->tenantOutcomeMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );
        $this->assertSame(
            $publishedStructureMappingsBefore,
            $publishedVersion->fresh()->structureMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );
        $this->assertSame(
            $draftCurriculumMappingsBeforePublish,
            $newPublishedVersion->curriculumMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );
        $this->assertSame(
            $draftOutcomeMappingsBeforePublish,
            $newPublishedVersion->tenantOutcomeMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );
        $this->assertSame(
            $draftStructureMappingsBeforePublish,
            $newPublishedVersion->structureMappings()->get()->map(fn ($mapping) => $mapping->getAttributes())->all()
        );

        // A DOCX question without CP/TP remains explicitly NOT_MAPPED.
        $unmappedQuestion = Question::create([
            'tenant_id' => $tenant->id,
            'owner_type' => 'SUBJECT',
            'owner_user_id' => null,
            'question_code' => 'INTEGRATION-DOCX-NOT-MAPPED',
            'status' => 'DRAFT',
            'subject_id' => $subjectC->id,
            'created_by' => $teacher->id,
            'updated_by' => $teacher->id,
        ]);
        $unmappedVersion = $unmappedQuestion->versions()->create([
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Soal tanpa pemetaan kurikulum.',
            'default_points' => 10,
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $teacher->id,
        ]);
        $unmappedResult = app(\App\Services\TeacherPortal\QuestionVersionCurriculumMappingService::class)
            ->sync($unmappedVersion, (string) $assignmentC->id, [], []);
        $this->assertSame('NOT_MAPPED', $unmappedResult['status']);
        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'question_version_id' => $unmappedVersion->id,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'question_version_id' => $unmappedVersion->id,
        ]);

        // A subject with no verified master structure remains honestly empty.
        Livewire::test(QuestionBank::class)
            ->call('openCreateModal')
            ->set('selectedAssignmentId', $assignmentC->id)
            ->assertSet('selectedSubjectId', $subjectC->id)
            ->assertViewHas('cpOptions', fn ($options) => $options->isEmpty())
            ->assertViewHas('outcomes', fn ($options) => $options->isEmpty())
            ->assertSee('Master CP/TP/ATP yang terverifikasi');

        // Permission is checked on submitted values even when a valid fixture exists.
        $role->permissions()->detach($permissions->firstWhere('name', 'curriculum.manage')->id);
        $teacher->unsetRelation('roles');
        $component->call('openEditModal', $question->id)
            ->set('selectedCpIds', ['forged-cp'])
            ->assertStatus(403);
    }

}
