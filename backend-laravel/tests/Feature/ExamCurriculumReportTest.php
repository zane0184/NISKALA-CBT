<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\Assessment;
use App\Models\ExamAttempt;
use App\Models\ExamQuestionScore;
use App\Models\ExamQuestionSnapshot;
use App\Models\ExamAttemptScore;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TenantCurriculumRegistration;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Curriculum;
use App\Models\Phase;
use App\Models\GradeLevel;
use App\Models\Rombel;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\QuestionVersionTenantOutcomeMapping;
use App\Models\TenantLearningOutcome;
use App\Services\TeacherPortal\ExamCurriculumAchievementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExamCurriculumReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    private function createSourceQuestionVersion(string $tenantId): string
    {
        $creator = \App\Models\User::factory()->create();
        $question = Question::query()->create([
            'tenant_id' => $tenantId,
            'created_by' => $creator->id,
        ]);
        $version = QuestionVersion::query()->create([
            'tenant_id' => $tenantId,
            'question_id' => $question->id,
            'question_type' => 'ESSAY',
            'stem' => 'Pertanyaan sumber',
            'created_by' => $creator->id,
        ]);

        return $version->id;
    }

    public function test_report_aggregates_auto_and_teacher_graded_scores_only_from_current_scoring_version(): void
    {
        $exam = Exam::factory()->create();
        $tenantId = $exam->tenant_id;
        $versionId = $this->createSourceQuestionVersion($tenantId);
        $curriculum = MultiCurriculum::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'MERDEKA',
            'name' => 'Kurikulum Merdeka',
            'status' => 'ACTIVE',
        ]);
        $curriculumVersion = MultiCurriculumVersion::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => '2026',
            'title' => 'Kurikulum Merdeka 2026',
            'status' => 'ACTIVE',
        ]);
        $subject = Subject::factory()->create(['tenant_id' => $tenantId]);
        $academicYear = AcademicYear::factory()->create(['tenant_id' => $tenantId]);
        $semester = Semester::query()->create([
            'tenant_id' => $tenantId,
            'academic_year_id' => $academicYear->id,
            'term' => '1',
            'is_active' => true,
        ]);
        $registration = TenantCurriculumRegistration::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $teacherUser = \App\Models\User::factory()->create();
        $teacherNik = str_pad((string) random_int(0, 9999999999999999), 16, '0', STR_PAD_LEFT);
        $teacher = TeacherProfile::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $teacherUser->id,
            'nik' => $teacherNik,
            'nip' => null,
            'nuptk' => null,
            'employee_identifier' => $teacherNik,
            'full_name' => $teacherUser->name,
            'employment_status' => 'HONORER',
        ]);
        $baseCurriculum = Curriculum::factory()->create(['tenant_id' => $tenantId]);
        $phase = Phase::factory()->create([
            'tenant_id' => $tenantId,
            'curriculum_id' => $baseCurriculum->id,
        ]);
        $gradeLevel = GradeLevel::factory()->create([
            'tenant_id' => $tenantId,
            'phase_id' => $phase->id,
        ]);
        $rombel = Rombel::factory()->create([
            'tenant_id' => $tenantId,
            'academic_year_id' => $academicYear->id,
            'grade_level_id' => $gradeLevel->id,
        ]);
        $assignment = TeacherSubjectAssignment::query()->create([
            'tenant_id' => $tenantId,
            'teacher_profile_id' => $teacher->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'tenant_curriculum_registration_id' => $registration->id,
        ]);
        $curriculumStructure = MultiCurriculumStructure::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'node_type' => 'ELEMENT',
            'code' => 'ELEM-1',
            'title' => 'Elemen pembelajaran',
            'status' => 'ACTIVE',
        ]);
        $cp = MultiLearningOutcome::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_structure_id' => $curriculumStructure->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'code' => 'CP.1',
            'outcome_type' => 'CP',
            'description' => 'Mengidentifikasi konsep',
            'status' => 'ACTIVE',
        ]);
        $tp = TenantLearningOutcome::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'curriculum_owner_id' => $tenantId,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $curriculumStructure->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $academicYear->id,
            'parent_cp_id' => $cp->id,
            'outcome_type' => 'TP',
            'code' => 'TP.1',
            'title' => 'Menjelaskan konsep',
            'description' => 'Menjelaskan konsep',
            'status' => 'PUBLISHED',
            'is_current' => true,
        ]);

        $snapshot = ExamQuestionSnapshot::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'source_question_id' => QuestionVersion::query()->findOrFail($versionId)->question_id,
            'source_question_version_id' => $versionId,
            'sequence' => 0,
            'points' => 10,
            'snapshot_stem' => 'Pertanyaan',
            'snapshot_options' => [],
        ]);
        QuestionVersionCurriculumMapping::query()->create([
            'tenant_id' => $tenantId,
            'question_version_id' => $versionId,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'multi_learning_outcome_id' => $cp->id,
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'mapping_role' => 'CP',
            'weight' => 1,
            'is_primary' => true,
        ]);
        QuestionVersionTenantOutcomeMapping::query()->create([
            'tenant_id' => $tenantId,
            'question_version_id' => $versionId,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'tenant_learning_outcome_id' => $tp->id,
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'mapping_role' => 'TP',
            'weight' => 1,
            'is_primary' => true,
        ]);

        foreach ([['AUTO_SCORED', 8], ['GRADED', 6]] as [$status, $awarded]) {
            $student = \App\Models\User::factory()->create();
            $participant = \App\Models\ExamParticipant::factory()->create([
                'exam_id' => $exam->id,
                'user_id' => $student->id,
            ]);
            $attempt = ExamAttempt::factory()->create([
                'exam_id' => $exam->id,
                'participant_id' => $participant->id,
                'status' => 'SUBMITTED',
            ]);
            $score = ExamAttemptScore::query()->create([
                'tenant_id' => $tenantId,
                'exam_id' => $exam->id,
                'attempt_id' => $attempt->id,
                'student_id' => $student->id,
                'raw_score' => $awarded,
                'max_score' => 10,
                'percentage' => $awarded * 10,
                'scoring_version' => 2,
                'grading_status' => 'FINALIZED',
                'calculated_at' => now(),
            ]);
            ExamAttemptScoreCurrent::query()->create([
                'tenant_id' => $tenantId,
                'attempt_id' => $attempt->id,
                'current_score_id' => $score->id,
                'scoring_version' => 2,
            ]);
            ExamQuestionScore::query()->create([
                'tenant_id' => $tenantId,
                'exam_id' => $exam->id,
                'attempt_id' => $attempt->id,
                'snapshot_id' => $snapshot->id,
                'student_id' => $student->id,
                'question_type' => 'ESSAY',
                'awarded_score' => $awarded,
                'max_score' => 10,
                'scoring_status' => $status,
                'scoring_version' => 2,
                'evaluated_answer_snapshot' => ['text' => 'Jawaban'],
            ]);
            // Deliberately insert a misleading historic version; it must not enter
            // the report after the active pointer has advanced to scoring version 2.
            ExamQuestionScore::query()->create([
                'tenant_id' => $tenantId,
                'exam_id' => $exam->id,
                'attempt_id' => $attempt->id,
                'snapshot_id' => $snapshot->id,
                'student_id' => $student->id,
                'question_type' => 'ESSAY',
                'awarded_score' => 0,
                'max_score' => 10,
                'scoring_status' => 'AUTO_SCORED',
                'scoring_version' => 1,
            ]);
        }

        $report = app(ExamCurriculumAchievementService::class)->forExam($exam);

        $this->assertSame(2, $report['graded_student_count']);
        $this->assertSame(70.0, $report['sections']['CP'][0]['average_achievement']);
        $this->assertSame(1, $report['sections']['CP'][0]['passed_student_count']);
        $this->assertSame(2, $report['sections']['TP'][0]['student_count']);
        $this->assertSame([], $report['sections']['ATP']);
    }

    public function test_legacy_unmapped_questions_use_read_only_curriculum_auto_mapping_when_master_exists(): void
    {
        $exam = Exam::factory()->create();
        $tenantId = $exam->tenant_id;
        $subject = Subject::factory()->create(['tenant_id' => $tenantId]);
        $academicYear = AcademicYear::factory()->create(['tenant_id' => $tenantId]);
        $semester = Semester::query()->create([
            'tenant_id' => $tenantId,
            'academic_year_id' => $academicYear->id,
            'term' => '1',
            'is_active' => true,
        ]);
        $curriculum = MultiCurriculum::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'MERDEKA-AUTO',
            'name' => 'Kurikulum Merdeka Auto Mapping',
            'status' => 'ACTIVE',
        ]);
        $curriculumVersion = MultiCurriculumVersion::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => '2026-AUTO',
            'title' => 'Kurikulum Merdeka Auto Mapping',
            'status' => 'ACTIVE',
        ]);
        $registration = TenantCurriculumRegistration::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $teacherUser = \App\Models\User::factory()->create();
        $teacherNik = str_pad((string) random_int(0, 9999999999999999), 16, '0', STR_PAD_LEFT);
        $teacher = TeacherProfile::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $teacherUser->id,
            'nik' => $teacherNik,
            'nip' => null,
            'nuptk' => null,
            'employee_identifier' => $teacherNik,
            'full_name' => $teacherUser->name,
            'employment_status' => 'HONORER',
        ]);
        $baseCurriculum = Curriculum::factory()->create(['tenant_id' => $tenantId]);
        $phase = Phase::factory()->create([
            'tenant_id' => $tenantId,
            'curriculum_id' => $baseCurriculum->id,
            'code' => 'FASE B',
        ]);
        $gradeLevel = GradeLevel::factory()->create([
            'tenant_id' => $tenantId,
            'phase_id' => $phase->id,
            'level' => 3,
        ]);
        $rombel = Rombel::factory()->create([
            'tenant_id' => $tenantId,
            'academic_year_id' => $academicYear->id,
            'grade_level_id' => $gradeLevel->id,
        ]);
        $assignment = TeacherSubjectAssignment::query()->create([
            'tenant_id' => $tenantId,
            'teacher_profile_id' => $teacher->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'tenant_curriculum_registration_id' => $registration->id,
        ]);
        $phaseNode = MultiCurriculumStructure::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'node_type' => 'PHASE',
            'code' => 'FASE B',
            'title' => 'Fase B',
            'status' => 'ACTIVE',
        ]);
        $subjectNode = MultiCurriculumStructure::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'parent_id' => $phaseNode->id,
            'node_type' => 'SUBJECT',
            'code' => $subject->code,
            'title' => $subject->name,
            'status' => 'ACTIVE',
        ]);
        $cp = MultiLearningOutcome::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'code' => 'CP.AUTO.1',
            'outcome_type' => 'CP',
            'description' => 'Mengenali proses fotosintesis pada tumbuhan',
            'status' => 'ACTIVE',
        ]);
        $tp = TenantLearningOutcome::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'curriculum_owner_id' => $tenantId,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $academicYear->id,
            'parent_cp_id' => $cp->id,
            'outcome_type' => 'TP',
            'code' => 'TP.AUTO.1',
            'title' => 'Menjelaskan proses fotosintesis',
            'description' => 'Menjelaskan proses fotosintesis pada tumbuhan',
            'status' => 'PUBLISHED',
            'is_current' => true,
        ]);
        $assessment = Assessment::factory()->create([
            'tenant_id' => $tenantId,
            'academic_year_id' => $academicYear->id,
            'subject_id' => $subject->id,
            'semester_id' => $semester->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $tenantId,
            'tenant_curriculum_registration_id' => $registration->id,
        ]);
        $exam->update(['assessment_id' => $assessment->id]);

        $versionId = $this->createSourceQuestionVersion($tenantId);
        $snapshot = ExamQuestionSnapshot::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'source_question_id' => QuestionVersion::query()->findOrFail($versionId)->question_id,
            'source_question_version_id' => $versionId,
            'sequence' => 0,
            'points' => 5,
            'snapshot_stem' => 'Jelaskan proses fotosintesis pada tumbuhan dan bagaimana proses tersebut berlangsung.',
            'snapshot_options' => [],
        ]);
        $student = \App\Models\User::factory()->create();
        $participant = \App\Models\ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'SUBMITTED',
        ]);
        $score = ExamAttemptScore::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'attempt_id' => $attempt->id,
            'student_id' => $student->id,
            'raw_score' => 4,
            'max_score' => 5,
            'percentage' => 80,
            'scoring_version' => 1,
            'grading_status' => 'FINALIZED',
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'tenant_id' => $tenantId,
            'attempt_id' => $attempt->id,
            'current_score_id' => $score->id,
            'scoring_version' => 1,
        ]);
        ExamQuestionScore::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'attempt_id' => $attempt->id,
            'snapshot_id' => $snapshot->id,
            'student_id' => $student->id,
            'question_type' => 'ESSAY',
            'awarded_score' => 4,
            'max_score' => 5,
            'scoring_status' => 'GRADED',
            'scoring_version' => 1,
        ]);

        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'tenant_id' => $tenantId,
            'question_version_id' => $versionId,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'tenant_id' => $tenantId,
            'question_version_id' => $versionId,
        ]);

        $report = app(ExamCurriculumAchievementService::class)->forExam($exam);

        $this->assertSame(1, $report['graded_student_count']);
        $this->assertSame(1, $report['sections']['CP'][0]['question_count']);
        $this->assertSame('CP.AUTO.1', $report['sections']['CP'][0]['code']);
        $this->assertSame('TP.AUTO.1', $report['sections']['TP'][0]['code']);
        $this->assertSame(0, $report['unmapped']['question_count']);
        $this->assertSame([], $report['sections']['ATP']);
    }

    public function test_not_mapped_questions_are_reported_without_failing_the_aggregation(): void
    {
        $exam = Exam::factory()->create();
        $tenantId = $exam->tenant_id;
        $student = \App\Models\User::factory()->create();
        $participant = \App\Models\ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'SUBMITTED',
        ]);
        $versionId = $this->createSourceQuestionVersion($tenantId);
        $snapshot = ExamQuestionSnapshot::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'source_question_id' => QuestionVersion::query()->findOrFail($versionId)->question_id,
            'source_question_version_id' => $versionId,
            'sequence' => 0,
            'points' => 5,
            'snapshot_stem' => 'Tidak dipetakan',
            'snapshot_options' => [],
        ]);
        $score = ExamAttemptScore::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'attempt_id' => $attempt->id,
            'student_id' => $student->id,
            'raw_score' => 3,
            'max_score' => 5,
            'percentage' => 60,
            'scoring_version' => 1,
            'grading_status' => 'FINALIZED',
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'tenant_id' => $tenantId,
            'attempt_id' => $attempt->id,
            'current_score_id' => $score->id,
            'scoring_version' => 1,
        ]);
        ExamQuestionScore::query()->create([
            'tenant_id' => $tenantId,
            'exam_id' => $exam->id,
            'attempt_id' => $attempt->id,
            'snapshot_id' => $snapshot->id,
            'student_id' => $student->id,
            'question_type' => 'MC',
            'awarded_score' => 3,
            'max_score' => 5,
            'scoring_status' => 'AUTO_SCORED',
            'scoring_version' => 1,
        ]);

        $report = app(ExamCurriculumAchievementService::class)->forExam($exam);

        $this->assertSame(1, $report['unmapped']['question_count']);
        $this->assertSame(60.0, $report['unmapped']['achievement_percentage']);
        $this->assertSame([], $report['sections']['CP']);
    }

    public function test_result_pages_expose_resolved_choice_labels_and_class_curriculum_summary(): void
    {
        $detailView = file_get_contents(resource_path('views/livewire/teacher/result-detail.blade.php'));
        $listComponent = file_get_contents(app_path('Livewire/Teacher/ResultList.php'));
        $listView = file_get_contents(resource_path('views/livewire/teacher/result-list.blade.php'));

        $this->assertStringContainsString("'COMPLEX_MULTIPLE_CHOICE'", $detailView);
        $this->assertStringContainsString("snapshot_options", $detailView);
        $this->assertStringContainsString("selected_option_id", $detailView);
        $this->assertStringContainsString('$resolvedOption', $detailView);
        $this->assertStringContainsString('chr(65 + $index)', $detailView);
        $this->assertStringContainsString("Benar", $detailView);
        $this->assertStringContainsString("Salah", $detailView);
        $this->assertStringNotContainsString("{{ " . '$payload' . "['selected_option_id'] ?? 'Tidak Dijawab' }}", $detailView);

        $this->assertStringContainsString('#[Computed]', $listComponent);
        $this->assertStringContainsString('classCurriculumAchievement', $listComponent);
        $this->assertStringContainsString('ExamCurriculumAchievementService::class', $listComponent);
        $this->assertStringContainsString('Rekap Ketercapaian CP / TP / ATP (Satu Kelas)', $listView);
        $this->assertStringContainsString("['average_achievement']", $listView);
        $this->assertStringContainsString("['question_count']", $listView);
        $this->assertStringContainsString("['status']", $listView);
    }

    public function test_result_detail_livewire_passes_curriculum_summary_to_report_view(): void
    {
        $this->assertStringContainsString(
            'ExamCurriculumAchievementService',
            file_get_contents(app_path('Livewire/Teacher/ResultDetail.php'))
        );
        $view = file_get_contents(resource_path('views/livewire/teacher/result-detail.blade.php'));

        $this->assertStringContainsString('Rekap Ketercapaian CP / TP / ATP', $view);
        $this->assertStringContainsString('$curriculumAchievement', $view);
        $this->assertStringContainsString('Belum Terpetakan', $view);
    }
}
