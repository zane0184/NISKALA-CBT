<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Models\Question;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Services\Questions\CurriculumAutoMappingResolver;
use App\Services\TeacherPortal\TeacherPortalDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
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
        $this->assertFalse($component->curriculumSelectionManuallyChanged);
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
}
