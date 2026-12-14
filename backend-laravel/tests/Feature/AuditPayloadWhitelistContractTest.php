<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditPayloadWhitelistContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_high_risk_model_payloads_are_reduced_to_event_specific_allowlists(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Whitelist School',
            'code' => 'AUDIT-WHITELIST',
            'nsm' => '123456789012',
            'npsn' => '12345678',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $audit = app(AuditService::class);

        $audit->log('CREATE_QUESTION', 'Question', 'question-1', null, [
            'id' => 'question-1',
            'status' => 'PUBLISHED',
            'visibility' => 'TENANT',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'phase_id' => 'phase-1',
            'grade_level_id' => 'grade-5',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'question_code' => 'Q-PRIVATE-01',
            'stem' => 'Question stem must not enter the audit log.',
            'options' => [['text' => 'Secret option', 'is_correct' => true]],
            'answer_key' => 'A',
            'explanation' => 'Private explanation',
            'media_path' => 'private/questions/q1.png',
        ]);

        $questionEvent = AuditLog::query()->where('action', 'CREATE_QUESTION')->sole();
        $this->assertAuditPayloadSame([
            'id' => 'question-1',
            'status' => 'PUBLISHED',
            'visibility' => 'TENANT',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'phase_id' => 'phase-1',
            'grade_level_id' => 'grade-5',
        ], $questionEvent->new_values);

        $examPayload = [
            'id' => 'exam-1',
            'assessment_id' => 'assessment-1',
            'status' => 'PUBLISHED',
            'duration_seconds' => 3600,
            'start_at' => '2026-12-03 08:00:00',
            'end_at' => '2026-12-03 09:00:00',
            'timezone' => 'Asia/Jakarta',
            'attempt_limit' => 1,
            'shuffle_questions' => true,
            'shuffle_options' => false,
            'show_result' => false,
            'show_correct_answer' => false,
            'allow_resume' => true,
            'auto_submit' => true,
            'require_token' => true,
            'token_mode' => 'MANUAL',
            'revision_number' => 2,
            'published_at' => '2026-12-02T08:00:00+07:00',
            'locked_at' => '2026-12-02T08:01:00+07:00',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'token' => 'SECRET123',
            'title' => 'Private exam title',
            'instructions' => 'Private exam instructions',
            'assessment_context_snapshot' => ['tenant_id' => $tenant->id, 'teacher_name' => 'Private Name'],
        ];

        $audit->log('CREATE', 'Exam', 'exam-1', null, $examPayload);
        $audit->log('UPDATE', 'Exam', 'exam-1', $examPayload, [
            ...$examPayload,
            'status' => 'CLOSED',
            'token' => 'ROTATED456',
        ]);
        $audit->log('DELETE', 'Exam', 'exam-1', $examPayload, null);

        $expectedExam = [
            'id' => 'exam-1',
            'assessment_id' => 'assessment-1',
            'status' => 'PUBLISHED',
            'duration_seconds' => 3600,
            'start_at' => '2026-12-03 08:00:00',
            'end_at' => '2026-12-03 09:00:00',
            'timezone' => 'Asia/Jakarta',
            'attempt_limit' => 1,
            'shuffle_questions' => true,
            'shuffle_options' => false,
            'show_result' => false,
            'show_correct_answer' => false,
            'allow_resume' => true,
            'auto_submit' => true,
            'require_token' => true,
            'revision_number' => 2,
            'published_at' => '2026-12-02T08:00:00+07:00',
            'locked_at' => '2026-12-02T08:01:00+07:00',
        ];
        $this->assertAuditPayloadSame($expectedExam, AuditLog::query()->where('action', 'CREATE')->where('entity_type', 'Exam')->sole()->new_values);
        $this->assertAuditPayloadSame($expectedExam, AuditLog::query()->where('action', 'UPDATE')->where('entity_type', 'Exam')->sole()->old_values);
        $this->assertSame('CLOSED', AuditLog::query()->where('action', 'UPDATE')->where('entity_type', 'Exam')->sole()->new_values['status']);
        $this->assertAuditPayloadSame($expectedExam, AuditLog::query()->where('action', 'DELETE')->where('entity_type', 'Exam')->sole()->old_values);

        $audit->log('DELETE', 'Assessment', 'assessment-1', [
            'id' => 'assessment-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'assessment_type' => 'SUMMATIVE',
            'status' => 'PUBLISHED',
            'weight' => '25.00',
            'assessment_function_option_id' => 'function-1',
            'assessment_scope_option_id' => 'scope-1',
            'instrument_type_option_id' => 'instrument-1',
            'delivery_mode_option_id' => 'mode-1',
            'teacher_subject_assignment_id' => 'assignment-1',
            'curriculum_version_id' => 'version-1',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'title' => 'Private assessment title',
            'description' => 'Private assessment description',
            'activity_name' => 'Private activity',
            'external_program_name' => 'Private external program',
            'assessment_taxonomy_owner_id' => $tenant->id,
            'curriculum_owner_id' => $tenant->id,
            'tenant_curriculum_registration_id' => 'registration-1',
            'curriculum_context_snapshot' => ['teacher_name' => 'Private Name'],
        ], null);

        $assessmentEvent = AuditLog::query()->where('action', 'DELETE')->where('entity_type', 'Assessment')->sole();
        $this->assertAuditPayloadSame([
            'id' => 'assessment-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'assessment_type' => 'SUMMATIVE',
            'status' => 'PUBLISHED',
            'weight' => '25.00',
            'assessment_function_option_id' => 'function-1',
            'assessment_scope_option_id' => 'scope-1',
            'instrument_type_option_id' => 'instrument-1',
            'delivery_mode_option_id' => 'mode-1',
            'teacher_subject_assignment_id' => 'assignment-1',
            'curriculum_version_id' => 'version-1',
        ], $assessmentEvent->old_values);

        $audit->log('UPDATE_MANUAL_SCORE', 'ExamQuestionScore', 'score-1', [
            'id' => 'score-1',
            'exam_id' => 'exam-1',
            'attempt_id' => 'attempt-1',
            'snapshot_id' => 'snapshot-1',
            'question_type' => 'ESSAY',
            'awarded_score' => '4.0000',
            'max_score' => '5.0000',
            'scoring_status' => 'GRADED',
            'scoring_rule_version' => 1,
            'scoring_version' => 2,
            'evaluated_at' => '2026-12-02T08:00:00+07:00',
            'graded_at' => '2026-12-02T08:30:00+07:00',
            'student_id' => 'student-private-id',
            'grader_id' => $user->id,
            'evaluated_answer_snapshot' => ['answer' => 'Private student answer'],
            'feedback' => 'Private feedback',
        ], null);

        $scoreEvent = AuditLog::query()->where('action', 'UPDATE_MANUAL_SCORE')->sole();
        $this->assertAuditPayloadSame([
            'id' => 'score-1',
            'exam_id' => 'exam-1',
            'attempt_id' => 'attempt-1',
            'snapshot_id' => 'snapshot-1',
            'question_type' => 'ESSAY',
            'awarded_score' => '4.0000',
            'max_score' => '5.0000',
            'scoring_status' => 'GRADED',
            'scoring_rule_version' => 1,
            'scoring_version' => 2,
            'evaluated_at' => '2026-12-02T08:00:00+07:00',
            'graded_at' => '2026-12-02T08:30:00+07:00',
        ], $scoreEvent->old_values);
    }

    public function test_curriculum_structure_crud_payloads_use_minimal_event_allowlists(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Curriculum Structure School',
            'code' => 'AUDIT-CURRICULUM-STRUCTURE',
            'nsm' => '123456789014',
            'npsn' => '12345680',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $cases = [
            'Curriculum' => [
                'id' => 'curriculum-1', 'name' => 'Kurikulum Merdeka', 'code' => 'KM',
                'status' => 'ACTIVE', 'is_active' => true,
            ],
            'Phase' => [
                'id' => 'phase-1', 'curriculum_id' => 'curriculum-1', 'name' => 'Fase C',
                'code' => 'C', 'status' => 'ACTIVE',
            ],
            'GradeLevel' => [
                'id' => 'grade-1', 'phase_id' => 'phase-1', 'name' => 'Kelas 5',
                'code' => '5', 'level' => 5, 'status' => 'ACTIVE',
            ],
            'Element' => [
                'id' => 'element-1', 'curriculum_id' => 'curriculum-1', 'phase_id' => 'phase-1',
                'subject_id' => 'subject-1', 'name' => 'Bilangan', 'code' => 'BIL',
                'order_index' => 1, 'status' => 'ACTIVE',
            ],
        ];

        foreach ($cases as $entityType => $allowedPayload) {
            $payload = [
                ...$allowedPayload,
                'tenant_id' => $tenant->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'description' => 'This free-text field is intentionally excluded.',
                'private_context' => ['student_name' => 'Private Student'],
            ];

            app(AuditService::class)->log('CREATE', $entityType, $allowedPayload['id'], null, $payload);
            app(AuditService::class)->log('UPDATE', $entityType, $allowedPayload['id'], $payload, $payload);
            app(AuditService::class)->log('DELETE', $entityType, $allowedPayload['id'], $payload, null);

            $this->assertAuditPayloadSame(
                $allowedPayload,
                AuditLog::query()->where('action', 'CREATE')->where('entity_type', $entityType)->sole()->new_values
            );
            $this->assertAuditPayloadSame(
                $allowedPayload,
                AuditLog::query()->where('action', 'UPDATE')->where('entity_type', $entityType)->sole()->old_values
            );
            $this->assertAuditPayloadSame(
                $allowedPayload,
                AuditLog::query()->where('action', 'UPDATE')->where('entity_type', $entityType)->sole()->new_values
            );
            $this->assertAuditPayloadSame(
                $allowedPayload,
                AuditLog::query()->where('action', 'DELETE')->where('entity_type', $entityType)->sole()->old_values
            );
        }
    }

    public function test_teacher_subject_assignment_audit_payloads_exclude_private_curriculum_context(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Teacher Assignment School',
            'code' => 'AUDIT-TEACHER-ASSIGNMENT',
            'nsm' => '123456789015',
            'npsn' => '12345681',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $payload = [
            'id' => 'assignment-1',
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
            'starts_at' => '2026-07-13',
            'ends_at' => '2026-12-31',
            'status' => 'ACTIVE',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'multi_curriculum_version_id' => 'curriculum-version-1',
            'curriculum_owner_id' => $tenant->id,
            'tenant_curriculum_registration_id' => 'registration-1',
            'curriculum_context_snapshot' => [
                'teacher_name' => 'Private Teacher Name',
                'teacher_email' => 'teacher@example.test',
                'curriculum_title' => 'Private registration context',
            ],
        ];

        $expected = [
            'id' => 'assignment-1',
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
            'starts_at' => '2026-07-13',
            'ends_at' => '2026-12-31',
            'status' => 'ACTIVE',
        ];

        $audit = app(AuditService::class);
        $audit->log('TEACHER_ASSIGNMENT_CREATE', 'TeacherSubjectAssignment', 'assignment-1', null, $payload);
        $audit->log('TEACHER_ASSIGNMENT_UPDATE', 'TeacherSubjectAssignment', 'assignment-1', $payload, [
            ...$payload,
            'ends_at' => '2027-01-15',
        ]);
        $audit->log('TEACHER_ASSIGNMENT_DEACTIVATE', 'TeacherSubjectAssignment', 'assignment-1', $payload, [
            ...$payload,
            'status' => 'INACTIVE',
        ]);

        $create = AuditLog::query()->where('action', 'TEACHER_ASSIGNMENT_CREATE')->sole();
        $this->assertAuditPayloadSame($expected, $create->new_values);
        $this->assertNull($create->old_values);

        $update = AuditLog::query()->where('action', 'TEACHER_ASSIGNMENT_UPDATE')->sole();
        $this->assertAuditPayloadSame($expected, $update->old_values);
        $this->assertAuditPayloadSame([...$expected, 'ends_at' => '2027-01-15'], $update->new_values);

        $deactivate = AuditLog::query()->where('action', 'TEACHER_ASSIGNMENT_DEACTIVATE')->sole();
        $this->assertAuditPayloadSame($expected, $deactivate->old_values);
        $this->assertAuditPayloadSame([...$expected, 'status' => 'INACTIVE'], $deactivate->new_values);
    }

    public function test_livewire_teacher_assignment_events_use_minimal_audit_allowlists(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Livewire Assignment School',
            'code' => 'AUDIT-LIVEWIRE-ASSIGNMENT',
            'nsm' => '123456789016',
            'npsn' => '12345682',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $audit = app(AuditService::class);
        $audit->log('TEACHER_SUBJECT_ASSIGNMENT_CREATED', 'TeacherSubjectAssignment', 'assignment-livewire-1', null, [
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'curriculum_context_snapshot' => [
                'teacher_name' => 'Private Teacher Name',
                'subject_official_structure_id' => 'private-structure-id',
            ],
        ]);

        $created = AuditLog::query()->where('action', 'TEACHER_SUBJECT_ASSIGNMENT_CREATED')->sole();
        $this->assertAuditPayloadSame([
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
        ], $created->new_values);
        $this->assertNull($created->old_values);

        $audit->log('TEACHER_SUBJECT_ASSIGNMENT_DELETED', 'TeacherSubjectAssignment', 'assignment-livewire-1', [
            'status' => 'ACTIVE',
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
            'tenant_id' => $tenant->id,
            'curriculum_context_snapshot' => ['teacher_name' => 'Private Teacher Name'],
        ], ['deleted' => true, 'tenant_id' => $tenant->id]);

        $deleted = AuditLog::query()->where('action', 'TEACHER_SUBJECT_ASSIGNMENT_DELETED')->sole();
        $this->assertAuditPayloadSame([
            'status' => 'ACTIVE',
            'teacher_profile_id' => 'teacher-profile-1',
            'subject_id' => 'subject-1',
            'rombel_id' => 'rombel-1',
        ], $deleted->old_values);
        $this->assertAuditPayloadSame(['deleted' => true], $deleted->new_values);
    }

    public function test_learning_objective_crud_audit_payloads_exclude_free_text_and_tenant_context(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Learning Objective School',
            'code' => 'AUDIT-LEARNING-OBJECTIVE',
            'nsm' => '123456789017',
            'npsn' => '12345683',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $audit = app(AuditService::class);
        $payload = [
            'id' => 'objective-1',
            'learning_outcome_id' => 'outcome-1',
            'code' => 'TP-01',
            'title' => 'Peserta didik memahami bilangan',
            'order_index' => 1,
            'status' => 'ACTIVE',
            'description' => 'Free text objective description must not be copied into AuditLog.',
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'private_context' => ['student_name' => 'Private Student'],
        ];

        $audit->log('CREATE', 'LearningObjective', 'objective-1', null, $payload);
        $audit->log('UPDATE', 'LearningObjective', 'objective-1', $payload, [
            ...$payload,
            'title' => 'Peserta didik membandingkan bilangan',
            'description' => 'Another free text value.',
        ]);
        $audit->log('DELETE', 'LearningObjective', 'objective-1', $payload, null);

        $expected = [
            'id' => 'objective-1',
            'learning_outcome_id' => 'outcome-1',
            'code' => 'TP-01',
            'title' => 'Peserta didik memahami bilangan',
            'order_index' => 1,
            'status' => 'ACTIVE',
        ];

        $created = AuditLog::query()->where('action', 'CREATE')->where('entity_type', 'LearningObjective')->sole();
        $this->assertAuditPayloadSame($expected, $created->new_values);
        $this->assertNull($created->old_values);

        $updated = AuditLog::query()->where('action', 'UPDATE')->where('entity_type', 'LearningObjective')->sole();
        $this->assertAuditPayloadSame($expected, $updated->old_values);
        $this->assertAuditPayloadSame([
            ...$expected,
            'title' => 'Peserta didik membandingkan bilangan',
        ], $updated->new_values);

        $deleted = AuditLog::query()->where('action', 'DELETE')->where('entity_type', 'LearningObjective')->sole();
        $this->assertAuditPayloadSame($expected, $deleted->old_values);
        $this->assertNull($deleted->new_values);
    }


    public function test_learning_outcome_and_path_crud_audit_payloads_preserve_only_version_identity(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Learning Structure School',
            'code' => 'AUDIT-LEARNING-STRUCTURE',
            'nsm' => '123456789018',
            'npsn' => '12345684',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $audit = app(AuditService::class);
        $outcomePayload = [
            'id' => 'outcome-1',
            'curriculum_id' => 'curriculum-1',
            'phase_id' => 'phase-1',
            'subject_id' => 'subject-1',
            'element_id' => 'element-1',
            'code' => 'CP-01',
            'tenant_id' => $tenant->id,
            'created_at' => '2026-12-02T08:00:00+07:00',
            'current_version' => [
                'id' => 'outcome-version-1',
                'learning_outcome_id' => 'outcome-1',
                'major_version' => 1,
                'minor_version' => 2,
                'status' => 'ACTIVE',
                'is_current' => true,
                'tenant_id' => $tenant->id,
                'title' => 'Private CP title',
                'description' => 'Private CP description',
                'created_by' => $user->id,
                'created_at' => '2026-12-02T08:00:00+07:00',
            ],
            'private_context' => ['teacher_name' => 'Private Teacher'],
        ];
        $updatedOutcome = [
            ...$outcomePayload,
            'current_version' => [
                ...$outcomePayload['current_version'],
                'id' => 'outcome-version-2',
                'minor_version' => 3,
                'title' => 'Another private CP title',
                'description' => 'Another private CP description',
            ],
        ];

        $audit->log('CREATE', 'LearningOutcome', 'outcome-1', null, array_diff_key($outcomePayload, ['current_version' => true]));
        $audit->log('UPDATE', 'LearningOutcome', 'outcome-1', $outcomePayload, $updatedOutcome);
        $audit->log('DELETE', 'LearningOutcome', 'outcome-1', array_diff_key($outcomePayload, ['current_version' => true]), null);

        $expectedOutcome = [
            'id' => 'outcome-1',
            'curriculum_id' => 'curriculum-1',
            'phase_id' => 'phase-1',
            'subject_id' => 'subject-1',
            'element_id' => 'element-1',
            'code' => 'CP-01',
            'current_version' => [
                'id' => 'outcome-version-1',
                'learning_outcome_id' => 'outcome-1',
                'major_version' => 1,
                'minor_version' => 2,
                'status' => 'ACTIVE',
                'is_current' => true,
            ],
        ];
        $createdOutcome = AuditLog::query()->where('action', 'CREATE')->where('entity_type', 'LearningOutcome')->sole();
        $this->assertAuditPayloadSame(array_diff_key($expectedOutcome, ['current_version' => true]), $createdOutcome->new_values);
        $this->assertNull($createdOutcome->old_values);

        $updatedOutcomeEvent = AuditLog::query()->where('action', 'UPDATE')->where('entity_type', 'LearningOutcome')->sole();
        $this->assertAuditPayloadSame($expectedOutcome, $updatedOutcomeEvent->old_values);
        $this->assertAuditPayloadSame([
            ...$expectedOutcome,
            'current_version' => [
                'id' => 'outcome-version-2',
                'learning_outcome_id' => 'outcome-1',
                'major_version' => 1,
                'minor_version' => 3,
                'status' => 'ACTIVE',
                'is_current' => true,
            ],
        ], $updatedOutcomeEvent->new_values);

        $deletedOutcome = AuditLog::query()->where('action', 'DELETE')->where('entity_type', 'LearningOutcome')->sole();
        $this->assertAuditPayloadSame(array_diff_key($expectedOutcome, ['current_version' => true]), $deletedOutcome->old_values);
        $this->assertNull($deletedOutcome->new_values);

        $pathPayload = [
            'id' => 'path-1',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'phase_id' => 'phase-1',
            'code' => 'ATP-01',
            'name' => 'Alur Tujuan Pembelajaran',
            'tenant_id' => $tenant->id,
            'current_version' => [
                'id' => 'path-version-1',
                'learning_path_id' => 'path-1',
                'major_version' => 2,
                'minor_version' => 0,
                'is_current' => true,
                'tenant_id' => $tenant->id,
                'description' => 'Private ATP description',
                'created_at' => '2026-12-02T08:00:00+07:00',
                'objectives' => [['id' => 'objective-private-1', 'title' => 'Private objective']],
            ],
            'private_context' => ['student_name' => 'Private Student'],
        ];
        $updatedPath = [
            ...$pathPayload,
            'name' => 'Alur Tujuan Pembelajaran Revisi',
            'current_version' => [
                ...$pathPayload['current_version'],
                'id' => 'path-version-2',
                'minor_version' => 1,
                'description' => 'Another private ATP description',
            ],
        ];

        $audit->log('CREATE', 'LearningPath', 'path-1', null, array_diff_key($pathPayload, ['current_version' => true]));
        $audit->log('UPDATE', 'LearningPath', 'path-1', $pathPayload, $updatedPath);
        $audit->log('DELETE', 'LearningPath', 'path-1', array_diff_key($pathPayload, ['current_version' => true]), null);

        $expectedPath = [
            'id' => 'path-1',
            'curriculum_id' => 'curriculum-1',
            'subject_id' => 'subject-1',
            'phase_id' => 'phase-1',
            'code' => 'ATP-01',
            'name' => 'Alur Tujuan Pembelajaran',
            'current_version' => [
                'id' => 'path-version-1',
                'learning_path_id' => 'path-1',
                'major_version' => 2,
                'minor_version' => 0,
                'is_current' => true,
            ],
        ];
        $createdPath = AuditLog::query()->where('action', 'CREATE')->where('entity_type', 'LearningPath')->sole();
        $this->assertAuditPayloadSame(array_diff_key($expectedPath, ['current_version' => true]), $createdPath->new_values);
        $this->assertNull($createdPath->old_values);

        $updatedPathEvent = AuditLog::query()->where('action', 'UPDATE')->where('entity_type', 'LearningPath')->sole();
        $this->assertAuditPayloadSame($expectedPath, $updatedPathEvent->old_values);
        $this->assertAuditPayloadSame([
            ...$expectedPath,
            'name' => 'Alur Tujuan Pembelajaran Revisi',
            'current_version' => [
                'id' => 'path-version-2',
                'learning_path_id' => 'path-1',
                'major_version' => 2,
                'minor_version' => 1,
                'is_current' => true,
            ],
        ], $updatedPathEvent->new_values);

        $deletedPath = AuditLog::query()->where('action', 'DELETE')->where('entity_type', 'LearningPath')->sole();
        $this->assertAuditPayloadSame(array_diff_key($expectedPath, ['current_version' => true]), $deletedPath->old_values);
        $this->assertNull($deletedPath->new_values);
    }

    public function test_sensitive_exam_attempt_answer_and_media_events_use_minimal_allowlists(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit CBT Sensitive Events School',
            'code' => 'AUDIT-CBT-SENSITIVE',
            'nsm' => '123456789014',
            'npsn' => '12345680',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $audit = app(AuditService::class);

        $audit->log('SAVE_ANSWER', 'ExamAttemptAnswer', 'answer-1', null, [
            'attempt_id' => 'attempt-1',
            'snapshot_id' => 'snapshot-1',
            'state' => 'ANSWERED',
            'revision_number' => 3,
            'answer_payload' => ['text' => 'Jawaban rahasia peserta'],
            'student_id' => 'student-private',
            'client_request_id' => 'request-private',
            'payload_hash' => 'hash-private',
        ]);
        $this->assertAuditPayloadSame([
            'attempt_id' => 'attempt-1',
            'snapshot_id' => 'snapshot-1',
            'state' => 'ANSWERED',
            'revision_number' => 3,
        ], AuditLog::query()->where('action', 'SAVE_ANSWER')->sole()->new_values);

        $audit->log('START_ATTEMPT', 'ExamAttempt', 'attempt-1', null, [
            'tenant_id' => $tenant->id,
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-1',
            'attempt_number' => 2,
            'status' => 'IN_PROGRESS',
            'started_at' => '2026-12-02T08:00:00+07:00',
            'expires_at' => '2026-12-02T09:00:00+07:00',
            'device_fingerprint' => 'private-device-fingerprint',
            'auth_session_hash' => 'private-auth-session',
        ]);
        $this->assertAuditPayloadSame([
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-1',
            'attempt_number' => 2,
            'status' => 'IN_PROGRESS',
            'started_at' => '2026-12-02T08:00:00+07:00',
            'expires_at' => '2026-12-02T09:00:00+07:00',
        ], AuditLog::query()->where('action', 'START_ATTEMPT')->where('entity_type', 'ExamAttempt')->sole()->new_values);

        $audit->log('START_ATTEMPT', 'Exam', 'exam-1', null, [
            'attempt_id' => 'attempt-1',
            'token' => 'private-token',
        ]);
        $this->assertAuditPayloadSame(
            ['attempt_id' => 'attempt-1'],
            AuditLog::query()->where('action', 'START_ATTEMPT')->where('entity_type', 'Exam')->sole()->new_values
        );

        $audit->log('SUBMIT_ATTEMPT', 'ExamAttempt', 'attempt-1', ['status' => 'IN_PROGRESS'], [
            'status' => 'SUBMITTED',
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-1',
            'closed_at' => '2026-12-02T08:45:00+07:00',
            'close_reason' => 'STUDENT_SUBMITTED',
            'device_fingerprint' => 'private-device-fingerprint',
            'fence_generation' => 9,
        ]);
        $this->assertAuditPayloadSame([
            'status' => 'IN_PROGRESS',
        ], AuditLog::query()->where('action', 'SUBMIT_ATTEMPT')->sole()->old_values);
        $this->assertAuditPayloadSame([
            'status' => 'SUBMITTED',
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-1',
            'closed_at' => '2026-12-02T08:45:00+07:00',
            'close_reason' => 'STUDENT_SUBMITTED',
        ], AuditLog::query()->where('action', 'SUBMIT_ATTEMPT')->sole()->new_values);

        $audit->log('EXPIRE_ATTEMPT', 'ExamAttempt', 'attempt-2', ['status' => 'IN_PROGRESS'], [
            'status' => 'EXPIRED',
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-2',
            'closed_at' => '2026-12-02T09:00:00+07:00',
            'close_reason' => 'SERVER_DEADLINE_REACHED',
            'expires_at' => '2026-12-02T09:00:00+07:00',
            'processed_at' => '2026-12-02T09:00:01+07:00',
            'score_id' => 'score-2',
            'scoring_skipped_reason' => 'MISSING_OR_INVALID_QUESTION_ORDER',
            'device_fingerprint' => 'private-device-fingerprint',
        ]);
        $this->assertAuditPayloadSame([
            'status' => 'EXPIRED',
            'exam_id' => 'exam-1',
            'participant_id' => 'participant-2',
            'closed_at' => '2026-12-02T09:00:00+07:00',
            'close_reason' => 'SERVER_DEADLINE_REACHED',
            'expires_at' => '2026-12-02T09:00:00+07:00',
            'processed_at' => '2026-12-02T09:00:01+07:00',
            'score_id' => 'score-2',
            'scoring_skipped_reason' => 'MISSING_OR_INVALID_QUESTION_ORDER',
        ], AuditLog::query()->where('action', 'EXPIRE_ATTEMPT')->sole()->new_values);

        $audit->log('SCORING_BLOCKED', 'ExamAttempt', 'attempt-1', null, [
            'status' => 'SUBMITTED',
            'reason_code' => 'DOMAIN_RULE',
            'reason' => 'SQLSTATE[HY000] private database message',
            'exception' => 'PrivateException',
        ]);
        $this->assertAuditPayloadSame([
            'status' => 'SUBMITTED',
            'reason_code' => 'DOMAIN_RULE',
        ], AuditLog::query()->where('action', 'SCORING_BLOCKED')->sole()->new_values);

        $mediaPayload = [
            'owner_type' => 'QUESTION',
            'owner_id' => 'question-1',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'file_size' => 4096,
        ];
        $audit->log('UPLOAD_MEDIA', 'MediaAsset', 'media-1', null, [
            ...$mediaPayload,
            'name' => 'NISN-1234567890-StudentName.png',
            'storage_path' => 'private/tenants/tenant-1/media/private.png',
            'uploaded_by' => $user->id,
        ]);
        $this->assertAuditPayloadSame($mediaPayload, AuditLog::query()->where('action', 'UPLOAD_MEDIA')->sole()->new_values);

        $audit->log('DELETE_MEDIA', 'MediaAsset', 'media-1', [
            ...$mediaPayload,
            'name' => 'NISN-1234567890-StudentName.png',
        ], null);
        $this->assertAuditPayloadSame($mediaPayload, AuditLog::query()->where('action', 'DELETE_MEDIA')->sole()->old_values);
    }

    public function test_docx_and_roster_import_events_use_event_specific_allowlists(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Import Contract School',
            'code' => 'AUDIT-IMPORT-CONTRACT',
            'nsm' => '123456789016',
            'npsn' => '12345682',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);
        $audit = app(AuditService::class);

        $audit->log('QUESTION_IMPORTED_FROM_DOCX', \App\Models\Question::class, 'question-docx-1', null, [
            'question_version_id' => 'version-1',
            'question_type' => 'MULTIPLE_CHOICE',
            'teacher_subject_assignment_id' => 'assignment-1',
            'source_file_sha256' => str_repeat('a', 64),
            'source_question_number' => 12,
            'cp_mapping_count' => 2,
            'outcome_mapping_count' => 3,
            'tenant_id' => $tenant->id,
            'stem' => 'Private question content',
            'answer_key' => 'A',
            'options' => [['content' => 'Private option', 'is_correct' => true]],
        ]);
        $this->assertAuditPayloadSame([
            'question_version_id' => 'version-1',
            'question_type' => 'MULTIPLE_CHOICE',
            'teacher_subject_assignment_id' => 'assignment-1',
            'source_file_sha256' => str_repeat('a', 64),
            'source_question_number' => 12,
            'cp_mapping_count' => 2,
            'outcome_mapping_count' => 3,
        ], AuditLog::query()->where('action', 'QUESTION_IMPORTED_FROM_DOCX')->sole()->new_values);

        $audit->log('QUESTION_VERSION_CURRICULUM_MAPPING_PENDING', \App\Models\QuestionVersion::class, 'version-1', null, [
            'teacher_subject_assignment_id' => 'assignment-1',
            'requested_cp_ids' => ['cp-1', 'cp-2'],
            'requested_outcome_ids' => ['tp-1'],
            'reason' => 'Pemetaan CP dan TP/ATP belum tervalidasi.',
            'tenant_id' => $tenant->id,
            'stem' => 'Do not retain question text',
        ]);
        $this->assertAuditPayloadSame([
            'teacher_subject_assignment_id' => 'assignment-1',
            'requested_cp_ids' => ['cp-1', 'cp-2'],
            'requested_outcome_ids' => ['tp-1'],
            'reason' => 'Pemetaan CP dan TP/ATP belum tervalidasi.',
        ], AuditLog::query()->where('action', 'QUESTION_VERSION_CURRICULUM_MAPPING_PENDING')->sole()->new_values);

        $audit->log('QUESTION_DOCX_MEDIA_ATTACHED', \App\Models\MediaAsset::class, 'media-stem-1', null, [
            'question_id' => 'question-docx-1',
            'question_version_id' => 'version-1',
            'source_file_sha256' => str_repeat('b', 64),
            'media_sha256' => str_repeat('c', 64),
            'storage_path' => 'private/tenants/secret/media/file.png',
            'original_name' => 'student-name.png',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertAuditPayloadSame([
            'question_id' => 'question-docx-1',
            'question_version_id' => 'version-1',
            'source_file_sha256' => str_repeat('b', 64),
            'media_sha256' => str_repeat('c', 64),
        ], AuditLog::query()->where('action', 'QUESTION_DOCX_MEDIA_ATTACHED')->sole()->new_values);

        $audit->log('QUESTION_DOCX_OPTION_MEDIA_ATTACHED', \App\Models\MediaAsset::class, 'media-option-1', null, [
            'question_id' => 'question-docx-1',
            'question_version_id' => 'version-1',
            'option_key' => 'B',
            'source_file_sha256' => str_repeat('d', 64),
            'media_sha256' => str_repeat('e', 64),
            'original_name' => 'private-option.png',
        ]);
        $this->assertAuditPayloadSame([
            'question_id' => 'question-docx-1',
            'question_version_id' => 'version-1',
            'option_key' => 'B',
            'source_file_sha256' => str_repeat('d', 64),
            'media_sha256' => str_repeat('e', 64),
        ], AuditLog::query()->where('action', 'QUESTION_DOCX_OPTION_MEDIA_ATTACHED')->sole()->new_values);

        $audit->log('QUESTION_DOCX_ITEM_NEEDS_REPAIR', 'DOCX_IMPORT_ITEM', 'docx-item-1', null, [
            'batch_id' => 'batch-1',
            'source_sequence' => 4,
            'source_question_number' => 7,
            'question_id' => null,
            'repair_reasons' => ['Source contains private student name and answer text.'],
            'source_payload' => ['stem' => 'Private question'],
        ]);
        $this->assertAuditPayloadSame([
            'batch_id' => 'batch-1',
            'source_sequence' => 4,
            'source_question_number' => 7,
            'question_id' => null,
        ], AuditLog::query()->where('action', 'QUESTION_DOCX_ITEM_NEEDS_REPAIR')->sole()->new_values);

        $audit->log('QUESTION_DOCX_ITEM_REPAIRED', 'DOCX_IMPORT_ITEM', 'docx-item-1', [
            'state' => 'NEEDS_REPAIR',
            'question_id' => null,
            'repair_reasons' => ['Private source-derived text'],
        ], [
            'state' => 'DRAFT_BY_CHOICE',
            'question_id' => 'question-docx-1',
            'repaired_payload' => ['stem' => 'Private question'],
        ]);
        $repairedEvent = AuditLog::query()->where('action', 'QUESTION_DOCX_ITEM_REPAIRED')->sole();
        $this->assertAuditPayloadSame(['state' => 'NEEDS_REPAIR', 'question_id' => null], $repairedEvent->old_values);
        $this->assertAuditPayloadSame(['state' => 'DRAFT_BY_CHOICE', 'question_id' => 'question-docx-1'], $repairedEvent->new_values);

        $audit->log('STUDENT_IMPORT_BATCH_COMPLETED', 'StudentImportBatch', 'student-batch-1', null, [
            'rombel_id' => 'rombel-1',
            'rombel_created' => false,
            'file_sha256' => str_repeat('f', 64),
            'total_rows' => 30,
            'imported_rows' => 30,
            'tenant_id' => $tenant->id,
            'uploaded_by' => $user->id,
            'credentials' => [['nisn' => '0001234567', 'password' => 'temporary-secret']],
        ]);
        $this->assertAuditPayloadSame([
            'rombel_id' => 'rombel-1',
            'rombel_created' => false,
            'file_sha256' => str_repeat('f', 64),
            'total_rows' => 30,
            'imported_rows' => 30,
        ], AuditLog::query()->where('action', 'STUDENT_IMPORT_BATCH_COMPLETED')->sole()->new_values);

        $audit->log('TEACHER_IMPORT_BATCH_COMPLETED', 'TeacherImportBatch', 'teacher-batch-1', null, [
            'file_sha256' => str_repeat('1', 64),
            'total_rows' => 8,
            'imported_rows' => 8,
            'tenant_id' => $tenant->id,
            'uploaded_by' => $user->id,
            'credentials' => [['nip' => '198001012000011001', 'password' => 'temporary-secret']],
        ]);
        $this->assertAuditPayloadSame([
            'file_sha256' => str_repeat('1', 64),
            'total_rows' => 8,
            'imported_rows' => 8,
        ], AuditLog::query()->where('action', 'TEACHER_IMPORT_BATCH_COMPLETED')->sole()->new_values);
    }

    public function test_report_view_and_export_events_keep_only_validated_report_metadata(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Report Contract School',
            'code' => 'AUDIT-REPORT-CONTRACT',
            'nsm' => '123456789017',
            'npsn' => '12345683',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);
        $audit = app(AuditService::class);

        $audit->log('REPORT_VIEW', 'Exam', 'exam-1', null, [
            'type' => 'rombel_report',
            'rombel_id' => 'rombel-1',
            'student_name' => 'Private Student',
            'filters' => ['status' => 'SUBMITTED', 'grading_status' => 'FINAL', 'rombel_id' => 'rombel-1', 'student_name' => 'Private Student'],
        ]);
        $this->assertAuditPayloadSame([
            'type' => 'rombel_report',
            'rombel_id' => 'rombel-1',
        ], AuditLog::query()->where('action', 'REPORT_VIEW')->where('entity_type', 'Exam')->sole()->new_values);

        $audit->log('REPORT_VIEW', 'User', 'student-1', null, [
            'type' => 'student_results',
            'filters' => ['subject_id' => 'subject-1'],
            'email' => 'private@example.com',
        ]);
        $this->assertAuditPayloadSame([
            'type' => 'student_results',
        ], AuditLog::query()->where('action', 'REPORT_VIEW')->where('entity_type', 'User')->sole()->new_values);

        $audit->log('REPORT_VIEW', 'Subject', 'subject-1', null, [
            'type' => 'subject_report',
            'academic_year_id' => 'year-1',
            'semester_id' => 'semester-1',
        ]);
        $this->assertAuditPayloadSame([
            'type' => 'subject_report',
        ], AuditLog::query()->where('action', 'REPORT_VIEW')->where('entity_type', 'Subject')->sole()->new_values);

        $audit->log('REPORT_EXPORT_EXCEL', 'Exam', 'exam-1', null, [
            'filters' => [
                'status' => 'SUBMITTED',
                'grading_status' => 'FINAL',
                'rombel_id' => 'rombel-1',
                'student_name' => 'Private Student',
                'nisn' => '0001234567',
            ],
            'file_name' => 'private-export.xlsx',
        ]);
        $this->assertAuditPayloadSame([
            'filters' => [
                'status' => 'SUBMITTED',
                'grading_status' => 'FINAL',
                'rombel_id' => 'rombel-1',
            ],
        ], AuditLog::query()->where('action', 'REPORT_EXPORT_EXCEL')->sole()->new_values);

        $audit->log('REPORT_EXPORT_PDF', 'Exam', 'exam-1', null, [
            'filters' => ['status' => 'SUBMITTED', 'grading_status' => 'FINAL', 'rombel_id' => 'rombel-1', 'token' => 'private-token'],
        ]);
        $this->assertAuditPayloadSame([
            'filters' => [
                'status' => 'SUBMITTED',
                'grading_status' => 'FINAL',
                'rombel_id' => 'rombel-1',
            ],
        ], AuditLog::query()->where('action', 'REPORT_EXPORT_PDF')->where('entity_type', 'Exam')->sole()->new_values);

        $audit->log('REPORT_EXPORT_PDF', 'User', 'student-1', null, [
            'type' => 'student_results',
            'filters' => ['subject_id' => 'subject-1'],
        ]);
        $this->assertAuditPayloadSame([
            'type' => 'student_results',
        ], AuditLog::query()->where('action', 'REPORT_EXPORT_PDF')->where('entity_type', 'User')->sole()->new_values);
    }

    public function test_question_bank_fqcn_events_keep_only_question_lifecycle_metadata(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Question Lifecycle School',
            'code' => 'AUDIT-QUESTION-LIFECYCLE',
            'nsm' => '123456789018',
            'npsn' => '12345684',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);
        $audit = app(AuditService::class);
        $entity = \App\Models\Question::class;

        $audit->log('CREATE_QUESTION', $entity, 'question-1', null, [
            'question_code' => 'Q-001',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-1',
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'teacher_subject_assignment_id' => 'assignment-1',
            'cp_mapping_count' => 2,
            'outcome_mapping_count' => 3,
            'option_count' => 4,
            'stem' => 'Private question stem',
            'explanation' => 'Private explanation',
            'answer_key' => 'A',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertAuditPayloadSame([
            'question_code' => 'Q-001',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-1',
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'teacher_subject_assignment_id' => 'assignment-1',
            'cp_mapping_count' => 2,
            'outcome_mapping_count' => 3,
            'option_count' => 4,
        ], AuditLog::query()->where('action', 'CREATE_QUESTION')->sole()->new_values);

        $audit->log('UPDATE_QUESTION', $entity, 'question-1', [
            'question_code' => 'Q-001',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-1',
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Old private stem',
        ], [
            'question_code' => 'Q-001-REV',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-2',
            'major_version' => 1,
            'minor_version' => 1,
            'question_type' => 'ESSAY',
            'teacher_subject_assignment_id' => 'assignment-1',
            'cp_mapping_count' => 1,
            'outcome_mapping_count' => 2,
            'option_count' => 0,
            'stem' => 'New private stem',
            'explanation' => 'Private explanation',
        ]);
        $updateEvent = AuditLog::query()->where('action', 'UPDATE_QUESTION')->sole();
        $this->assertAuditPayloadSame([
            'question_code' => 'Q-001',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-1',
            'question_type' => 'MULTIPLE_CHOICE',
        ], $updateEvent->old_values);
        $this->assertAuditPayloadSame([
            'question_code' => 'Q-001-REV',
            'subject_id' => 'subject-1',
            'status' => 'DRAFT',
            'question_version_id' => 'version-2',
            'major_version' => 1,
            'minor_version' => 1,
            'question_type' => 'ESSAY',
            'teacher_subject_assignment_id' => 'assignment-1',
            'cp_mapping_count' => 1,
            'outcome_mapping_count' => 2,
            'option_count' => 0,
        ], $updateEvent->new_values);

        $audit->log('PUBLISH_QUESTION', $entity, 'question-1', [
            'question_status' => 'DRAFT',
            'version_status' => 'DRAFT',
            'question_version_id' => 'version-2',
        ], [
            'question_status' => 'PUBLISHED',
            'version_status' => 'PUBLISHED',
            'question_version_id' => 'version-2',
            'curriculum_mapping_status' => 'MAPPED',
            'stem' => 'Private published stem',
        ]);
        $publishEvent = AuditLog::query()->where('action', 'PUBLISH_QUESTION')->sole();
        $this->assertAuditPayloadSame([
            'question_status' => 'DRAFT',
            'version_status' => 'DRAFT',
            'question_version_id' => 'version-2',
        ], $publishEvent->old_values);
        $this->assertAuditPayloadSame([
            'question_status' => 'PUBLISHED',
            'version_status' => 'PUBLISHED',
            'question_version_id' => 'version-2',
            'curriculum_mapping_status' => 'MAPPED',
        ], $publishEvent->new_values);

        $audit->log('ARCHIVE_QUESTION', $entity, 'question-1', [
            'question_code' => 'Q-001-REV',
            'status' => 'PUBLISHED',
            'current_version_id' => 'version-2',
        ], [
            'status' => 'ARCHIVED',
            'soft_deleted' => true,
            'student_name' => 'Private Student',
        ]);
        $archiveEvent = AuditLog::query()->where('action', 'ARCHIVE_QUESTION')->sole();
        $this->assertAuditPayloadSame([
            'question_code' => 'Q-001-REV',
            'status' => 'PUBLISHED',
            'current_version_id' => 'version-2',
        ], $archiveEvent->old_values);
        $this->assertAuditPayloadSame([
            'status' => 'ARCHIVED',
            'soft_deleted' => true,
        ], $archiveEvent->new_values);

        $audit->log('QUESTION_DOCX_RICH_CONTENT_REVIEWED', \App\Models\QuestionVersion::class, 'version-2', [
            'requires_manual_review' => true,
        ], [
            'requires_manual_review' => false,
            'reviewed_at' => '2026-12-02T10:00:00+07:00',
            'reviewed_by' => $user->id,
            'rich_content' => ['preview_runs' => ['private document content']],
        ]);
        $reviewEvent = AuditLog::query()->where('action', 'QUESTION_DOCX_RICH_CONTENT_REVIEWED')->sole();
        $this->assertAuditPayloadSame(['requires_manual_review' => true], $reviewEvent->old_values);
        $this->assertAuditPayloadSame([
            'requires_manual_review' => false,
            'reviewed_at' => '2026-12-02T10:00:00+07:00',
        ], $reviewEvent->new_values);
    }

    public function test_unmapped_audit_events_keep_legacy_sanitizer_behavior(): void
    {
        $tenant = Tenant::create([
            'name' => 'Audit Fallback School',
            'code' => 'AUDIT-FALLBACK',
            'nsm' => '123456789013',
            'npsn' => '12345679',
            'status' => 'ACTIVE',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        app(AuditService::class)->log(
            'UNMAPPED_AUDIT_EVENT',
            'LocalEntity',
            'entity-1',
            null,
            [
                'tenant_id' => $tenant->id,
                'password' => 'must-redact',
                'status' => 'ACTIVE',
            ]
        );

        $event = AuditLog::query()->where('action', 'UNMAPPED_AUDIT_EVENT')->sole();
        $this->assertAuditPayloadSame([
            'password' => '[REDACTED]',
            'status' => 'ACTIVE',
        ], $event->new_values);
    }
    private function assertAuditPayloadSame(array $expected, ?array $actual): void
    {
        if ($actual === null) {
            $this->fail('Expected an audit payload array, received null.');
        }

        $this->assertSame(
            $this->normalizeAuditPayload($expected),
            $this->normalizeAuditPayload($actual)
        );
    }

    private function normalizeAuditPayload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->normalizeAuditPayload($value);
            }
        }

        if (!array_is_list($payload)) {
            ksort($payload);
        }

        return $payload;
    }

}
