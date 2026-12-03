<?php

namespace App\Services;

class AuditPayloadSanitizer
{
    private const SHORT_IDENTIFIER_KEYS = ['nip', 'nik', 'nisn', 'nis', 'nuptk'];

    private const EVENT_FIELD_ALLOWLISTS = [
        'Curriculum' => [
            'CREATE' => ['id', 'name', 'code', 'status', 'is_active'],
            'UPDATE' => ['id', 'name', 'code', 'status', 'is_active'],
            'DELETE' => ['id', 'name', 'code', 'status', 'is_active'],
        ],
        'Phase' => [
            'CREATE' => ['id', 'curriculum_id', 'name', 'code', 'status'],
            'UPDATE' => ['id', 'curriculum_id', 'name', 'code', 'status'],
            'DELETE' => ['id', 'curriculum_id', 'name', 'code', 'status'],
        ],
        'GradeLevel' => [
            'CREATE' => ['id', 'phase_id', 'name', 'code', 'level', 'status'],
            'UPDATE' => ['id', 'phase_id', 'name', 'code', 'level', 'status'],
            'DELETE' => ['id', 'phase_id', 'name', 'code', 'level', 'status'],
        ],
        'Element' => [
            'CREATE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'name', 'code', 'order_index', 'status'],
            'UPDATE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'name', 'code', 'order_index', 'status'],
            'DELETE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'name', 'code', 'order_index', 'status'],
        ],
        'LearningObjective' => [
            'CREATE' => ['id', 'learning_outcome_id', 'code', 'title', 'order_index', 'status'],
            'UPDATE' => ['id', 'learning_outcome_id', 'code', 'title', 'order_index', 'status'],
            'DELETE' => ['id', 'learning_outcome_id', 'code', 'title', 'order_index', 'status'],
        ],
        'LearningOutcome' => [
            'CREATE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'element_id', 'code', 'current_version'],
            'UPDATE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'element_id', 'code', 'current_version'],
            'DELETE' => ['id', 'curriculum_id', 'phase_id', 'subject_id', 'element_id', 'code', 'current_version'],
        ],
        'LearningPath' => [
            'CREATE' => ['id', 'curriculum_id', 'subject_id', 'phase_id', 'code', 'name', 'current_version'],
            'UPDATE' => ['id', 'curriculum_id', 'subject_id', 'phase_id', 'code', 'name', 'current_version'],
            'DELETE' => ['id', 'curriculum_id', 'subject_id', 'phase_id', 'code', 'name', 'current_version'],
        ],
        'TeacherSubjectAssignment' => [
            'TEACHER_SUBJECT_ASSIGNMENT_CREATED' => [
                'teacher_profile_id', 'subject_id', 'rombel_id',
                'academic_year_id', 'semester_id',
            ],
            'TEACHER_SUBJECT_ASSIGNMENT_DELETED' => [
                'status', 'teacher_profile_id', 'subject_id', 'rombel_id', 'deleted',
            ],
            'TEACHER_ASSIGNMENT_CREATE' => [
                'id', 'teacher_profile_id', 'subject_id', 'rombel_id',
                'academic_year_id', 'semester_id', 'starts_at', 'ends_at', 'status',
            ],
            'TEACHER_ASSIGNMENT_UPDATE' => [
                'id', 'teacher_profile_id', 'subject_id', 'rombel_id',
                'academic_year_id', 'semester_id', 'starts_at', 'ends_at', 'status',
            ],
            'TEACHER_ASSIGNMENT_DEACTIVATE' => [
                'id', 'teacher_profile_id', 'subject_id', 'rombel_id',
                'academic_year_id', 'semester_id', 'starts_at', 'ends_at', 'status',
            ],
        ],
        'Question' => [
            'CREATE_QUESTION' => [
                'id', 'status', 'visibility', 'curriculum_id', 'subject_id',
                'phase_id', 'grade_level_id',
            ],
        ],
        // DOCX import persists model FQCN entity types; keep these event contracts
        // separate from the ordinary Question CRUD alias.
        // QuestionBank and import services currently write model FQCN entity types.
        // Keep each persisted action explicit until historical entity types are migrated.
        'App\\Models\\Question' => [
            'CREATE_QUESTION' => [
                'question_code', 'subject_id', 'status', 'question_version_id',
                'major_version', 'minor_version', 'question_type',
                'teacher_subject_assignment_id', 'cp_mapping_count', 'outcome_mapping_count', 'option_count',
            ],
            'UPDATE_QUESTION' => [
                'question_code', 'subject_id', 'status', 'question_version_id',
                'major_version', 'minor_version', 'question_type',
                'teacher_subject_assignment_id', 'cp_mapping_count', 'outcome_mapping_count', 'option_count',
            ],
            'PUBLISH_QUESTION' => [
                'question_status', 'version_status', 'question_version_id', 'curriculum_mapping_status',
            ],
            'ARCHIVE_QUESTION' => ['question_code', 'status', 'current_version_id', 'soft_deleted'],
            'QUESTION_IMPORTED_FROM_DOCX' => [
                'question_version_id', 'question_type', 'teacher_subject_assignment_id',
                'source_file_sha256', 'source_question_number',
                'cp_mapping_count', 'outcome_mapping_count',
            ],
        ],
        'App\\Models\\QuestionVersion' => [
            'QUESTION_VERSION_CURRICULUM_MAPPING_PENDING' => [
                'teacher_subject_assignment_id', 'requested_cp_ids', 'requested_outcome_ids', 'reason',
            ],
            'QUESTION_DOCX_RICH_CONTENT_REVIEWED' => [
                'requires_manual_review', 'reviewed_at',
            ],
        ],
        'DOCX_IMPORT_ITEM' => [
            'QUESTION_DOCX_ITEM_NEEDS_REPAIR' => [
                'batch_id', 'source_sequence', 'source_question_number', 'question_id',
            ],
            'QUESTION_DOCX_ITEM_REPAIRED' => ['state', 'question_id', 'batch_id', 'source_sequence', 'source_file_sha256'],
        ],
        'StudentImportBatch' => [
            'STUDENT_IMPORT_BATCH_COMPLETED' => [
                'rombel_id', 'rombel_created', 'file_sha256', 'total_rows', 'imported_rows',
            ],
        ],
        'TeacherImportBatch' => [
            'TEACHER_IMPORT_BATCH_COMPLETED' => ['file_sha256', 'total_rows', 'imported_rows'],
        ],
        'StudentImportAttempt' => [
            'STUDENT_IMPORT_ATTEMPT_FAILED' => [
                'file_sha256', 'total_rows', 'invalid_rows', 'failure_code', 'failure_stage',
            ],
        ],
        'TeacherImportAttempt' => [
            'TEACHER_IMPORT_ATTEMPT_FAILED' => [
                'file_sha256', 'total_rows', 'invalid_rows', 'failure_code', 'failure_stage',
            ],
        ],
        'Exam' => [
            'CREATE' => [
                'id', 'assessment_id', 'status', 'duration_seconds', 'start_at', 'end_at',
                'timezone', 'attempt_limit', 'shuffle_questions', 'shuffle_options',
                'show_result', 'show_correct_answer', 'allow_resume', 'auto_submit',
                'require_token', 'revision_number', 'published_at', 'locked_at',
            ],
            'UPDATE' => [
                'id', 'assessment_id', 'status', 'duration_seconds', 'start_at', 'end_at',
                'timezone', 'attempt_limit', 'shuffle_questions', 'shuffle_options',
                'show_result', 'show_correct_answer', 'allow_resume', 'auto_submit',
                'require_token', 'revision_number', 'published_at', 'locked_at',
            ],
            'DELETE' => [
                'id', 'assessment_id', 'status', 'duration_seconds', 'start_at', 'end_at',
                'timezone', 'attempt_limit', 'shuffle_questions', 'shuffle_options',
                'show_result', 'show_correct_answer', 'allow_resume', 'auto_submit',
                'require_token', 'revision_number', 'published_at', 'locked_at',
            ],
            'START_ATTEMPT' => ['attempt_id'],
            'REPORT_VIEW' => ['type', 'rombel_id'],
            'REPORT_EXPORT_EXCEL' => ['filters'],
            'REPORT_EXPORT_PDF' => ['filters', 'type'],
        ],
        'User' => [
            'REPORT_VIEW' => ['type'],
            'REPORT_EXPORT_PDF' => ['type'],
        ],
        'Subject' => [
            'REPORT_VIEW' => ['type'],
        ],
        'Assessment' => [
            'DELETE' => [
                'id', 'academic_year_id', 'semester_id', 'curriculum_id', 'subject_id',
                'assessment_type', 'status', 'weight', 'assessment_function_option_id',
                'assessment_scope_option_id', 'instrument_type_option_id',
                'delivery_mode_option_id', 'teacher_subject_assignment_id', 'curriculum_version_id',
            ],
        ],
        'ExamAttemptAnswer' => [
            'SAVE_ANSWER' => ['attempt_id', 'snapshot_id', 'state', 'revision_number'],
        ],
        'ExamAttempt' => [
            'START_ATTEMPT' => ['exam_id', 'participant_id', 'attempt_number', 'status', 'started_at', 'expires_at'],
            'SUBMIT_ATTEMPT' => ['status', 'exam_id', 'participant_id', 'closed_at', 'close_reason'],
            'EXPIRE_ATTEMPT' => [
                'status', 'exam_id', 'participant_id', 'closed_at', 'close_reason',
                'expires_at', 'processed_at', 'score_id', 'scoring_skipped_reason',
            ],
            'SCORING_BLOCKED' => ['status', 'reason_code'],
            'ATTEMPT_DEVICE_TAKEOVER_RELEASE' => ['status', 'fence_generation', 'reason'],
            'ATTEMPT_FORCE_SUBMIT' => ['status', 'submitted_at', 'participant_status', 'fence_generation', 'reason'],
            'ATTEMPT_RESET' => ['status', 'participant_status', 'fence_generation', 'reason'],
            'ATTEMPT_TIME_EXTENDED' => ['expires_at', 'minutes_added', 'reason'],
        ],
        // ExamAttemptControlService historically writes the model FQCN,
        // while API writers use the short entity alias above. Both must receive
        // the same event-specific contract without changing stored entity_type.
        'App\\Models\\ExamAttempt' => [
            'ATTEMPT_DEVICE_TAKEOVER_RELEASE' => ['status', 'fence_generation', 'reason'],
            'ATTEMPT_FORCE_SUBMIT' => ['status', 'submitted_at', 'participant_status', 'fence_generation', 'reason'],
            'ATTEMPT_RESET' => ['status', 'participant_status', 'fence_generation', 'reason'],
            'ATTEMPT_TIME_EXTENDED' => ['expires_at', 'minutes_added', 'reason'],
        ],
        'ExamProctorAssignment' => [
            'EXAM_PROCTOR_ASSIGNMENT_CREATE' => [
                'id', 'exam_id', 'proctor_user_id', 'status', 'starts_at', 'expires_at', 'revoked_at', 'assignment_reason',
            ],
            'EXAM_PROCTOR_ASSIGNMENT_RENEW' => [
                'id', 'exam_id', 'proctor_user_id', 'status', 'starts_at', 'expires_at', 'revoked_at', 'assignment_reason', 'revoke_reason',
            ],
            'EXAM_PROCTOR_ASSIGNMENT_REVOKE' => [
                'id', 'exam_id', 'proctor_user_id', 'status', 'starts_at', 'expires_at', 'revoked_at', 'assignment_reason', 'revoke_reason',
            ],
        ],
        'MediaAsset' => [
            'UPLOAD_MEDIA' => ['owner_type', 'owner_id', 'mime_type', 'extension', 'file_size'],
            'DELETE_MEDIA' => ['owner_type', 'owner_id', 'mime_type', 'extension', 'file_size'],
        ],
        'App\\Models\\MediaAsset' => [
            'QUESTION_DOCX_MEDIA_ATTACHED' => [
                'question_id', 'question_version_id', 'source_file_sha256', 'media_sha256',
            ],
            'QUESTION_DOCX_OPTION_MEDIA_ATTACHED' => [
                'question_id', 'question_version_id', 'option_key', 'source_file_sha256', 'media_sha256',
            ],
        ],
        'ExamQuestionScore' => [
            'UPDATE_MANUAL_SCORE' => [
                'id', 'exam_id', 'attempt_id', 'snapshot_id', 'question_type',
                'awarded_score', 'max_score', 'scoring_status', 'scoring_rule_version',
                'scoring_version', 'evaluated_at', 'graded_at',
            ],
        ],
    ];

    private const NESTED_EVENT_FIELD_ALLOWLISTS = [
        'Exam' => [
            'filters' => ['status', 'grading_status', 'rombel_id'],
        ],
        'LearningOutcome' => [
            'current_version' => ['id', 'learning_outcome_id', 'major_version', 'minor_version', 'status', 'is_current'],
        ],
        'LearningPath' => [
            'current_version' => ['id', 'learning_path_id', 'major_version', 'minor_version', 'is_current'],
        ],
    ];

    private const LEGACY_OPERATIONAL_IDENTITY_KEYS = ['tenantid', 'tenantcode', 'tenantcontext'];
    private const SENSITIVE_KEY_FRAGMENTS = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'cookie',
        'credential', 'apikey', 'privatekey', 'publickey',
        'email', 'phone', 'mobile', 'telephone', 'contactnumber',
        'employeeidentifier', 'identifier',
        'address', 'birthdate', 'birthplace', 'fullname', 'studentname',
        'teachername', 'parentname', 'guardianname',
        'studentid', 'graderid', 'devicefingerprint', 'devicebindingid',
        'installationuuid', 'installationid',
        'answerpayload', 'answersnapshot', 'evaluatedanswersnapshot', 'feedback',
        'originalname', 'filename', 'ipaddress', 'useragent',
        'exception', 'error',
    ];

    public function sanitize(?array $values): ?array
    {
        return $values === null ? null : $this->sanitizeArray($values);
    }

    public function sanitizeForEvent(string $action, string $entityType, ?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $allowlist = self::EVENT_FIELD_ALLOWLISTS[$entityType][$action] ?? null;
        if ($allowlist === null) {
            return $this->sanitize($values);
        }

        $filtered = array_intersect_key($values, array_flip($allowlist));

        foreach (self::NESTED_EVENT_FIELD_ALLOWLISTS[$entityType] ?? [] as $nestedKey => $nestedAllowlist) {
            if (!array_key_exists($nestedKey, $filtered)) {
                continue;
            }

            if ($filtered[$nestedKey] === null) {
                continue;
            }

            if (!is_array($filtered[$nestedKey])) {
                unset($filtered[$nestedKey]);
                continue;
            }

            $filtered[$nestedKey] = array_intersect_key(
                $filtered[$nestedKey],
                array_flip($nestedAllowlist)
            );
        }

        return $this->sanitize($filtered);
    }

    public function anonymizeIpAddress(?string $ipAddress): ?string
    {
        if ($ipAddress === null || trim($ipAddress) === '') {
            return null;
        }

        $packed = @inet_pton(trim($ipAddress));
        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 4) {
            $packed[3] = "\0";
        } elseif (strlen($packed) === 16) {
            for ($index = 6; $index < 16; $index++) {
                $packed[$index] = "\0";
            }
        } else {
            return null;
        }

        $anonymized = inet_ntop($packed);
        return $anonymized === false ? null : $anonymized;
    }

    public function fingerprintUserAgent(?string $userAgent): ?string
    {
        $userAgent = trim((string) $userAgent);
        $applicationKey = (string) config('app.key');

        if ($userAgent === '' || $applicationKey === '') {
            return null;
        }

        return 'ua:' . substr(hash_hmac('sha256', $userAgent, $applicationKey), 0, 20);
    }

    private function sanitizeFreeTextReason(string $reason): string
    {
        $reason = preg_replace('/(?<!\\d)(?:\\+?62|0)[\\d\\s().-]{6,16}\\d(?!\\d)/', '[REDACTED]', $reason) ?? $reason;
        $reason = preg_replace('/(?<!\\d)\\d{10,18}(?!\\d)/', '[REDACTED]', $reason) ?? $reason;
        $reason = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i', '[REDACTED]', $reason) ?? $reason;

        return $reason;
    }

    private function sanitizeArray(array $values): array
    {
        $sanitized = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $camelCaseSeparated = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);
                $normalizedKey = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
                $keyTokens = preg_split('/[^a-z0-9]+/i', $camelCaseSeparated, -1, PREG_SPLIT_NO_EMPTY) ?: [];

                if (str_contains($normalizedKey, 'reason') && is_string($value)) {
                    $sanitized[$key] = $this->sanitizeFreeTextReason($value);
                    continue;
                }

                if (in_array($normalizedKey, self::SHORT_IDENTIFIER_KEYS, true)
                    || array_intersect(array_map('strtolower', $keyTokens), self::SHORT_IDENTIFIER_KEYS) !== []) {
                    $sanitized[$key] = '[REDACTED]';
                    continue;
                }

                if (in_array($normalizedKey, self::LEGACY_OPERATIONAL_IDENTITY_KEYS, true)) {
                    continue;
                }

                // The requirement flag is safe only as a boolean; never preserve a token value.
                if ($normalizedKey === 'requiretoken' && is_bool($value)) {
                    $sanitized[$key] = $value;
                    continue;
                }

                foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
                    if (str_contains($normalizedKey, $fragment)) {
                        $sanitized[$key] = '[REDACTED]';
                        continue 2;
                    }
                }
            }

            $sanitized[$key] = is_array($value)
                ? $this->sanitizeArray($value)
                : $value;
        }

        return $sanitized;
    }
}
