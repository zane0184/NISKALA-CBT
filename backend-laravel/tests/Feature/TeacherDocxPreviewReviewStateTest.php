<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Questions\DocxQuestionParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeacherDocxPreviewReviewStateTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_preview_review_reasons_are_recomputed_from_current_question_values(): void
    {
        $component = new QuestionDocxImport();
        $method = new \ReflectionMethod($component, 'reviewReasons');

        $question = [
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => '',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan B', 'is_correct' => false],
            ],
            'errors' => [
                'Teks soal belum ditemukan.',
                'Kunci jawaban pilihan belum lengkap atau tidak sesuai jenis soal.',
            ],
        ];

        $this->assertCount(2, $method->invoke($component, $question));

        $question['stem'] = 'Berapakah hasil dua ditambah dua?';
        $question['options'][1]['is_correct'] = true;

        $this->assertSame([], $method->invoke($component, $question));
    }

    public function test_preview_summary_and_item_badges_follow_live_question_edits(): void
    {
        \Illuminate\Support\Facades\Cache::shouldReceive('put')->twice();

        $component = new QuestionDocxImport();
        $question = [
            'source_number' => 1,
            'question_type' => 'MULTIPLE_CHOICE',
            'publish_on_import' => true,
            'stem' => '',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan B', 'is_correct' => false],
            ],
            'errors' => [
                'Teks soal belum ditemukan.',
                'Kunci jawaban pilihan belum lengkap atau tidak sesuai jenis soal.',
            ],
        ];

        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        $persist = new \ReflectionMethod($component, 'persistQuestionCache');

        $persist->invoke($component);
        $this->assertSame(0, $component->summary['valid']);
        $this->assertSame(1, $component->summary['invalid']);
        $this->assertSame('Perlu Cek', $component->questionSummaries[0]['status']);

        $question['stem'] = 'Berapakah hasil dua ditambah dua?';
        $question['options'][1]['is_correct'] = true;
        $questions->setValue($component, [$question]);
        $persist->invoke($component);

        $this->assertSame(1, $component->summary['valid']);
        $this->assertSame(0, $component->summary['invalid']);
        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }


    public function test_preview_applies_multiple_response_source_key_and_preserves_pgk_type(): void
    {
        $component = new QuestionDocxImport();
        $apply = new \ReflectionMethod($component, 'applyParsedAnswerKey');
        $question = [
            'question_type' => 'MULTIPLE_RESPONSE',
            'stem' => 'Pilih dua jawaban yang benar.',
            'source_answer_key' => [
                'text' => 'Pernyataan 1 & 3',
                'status' => 'APPLIED_AUTOMATICALLY',
            ],
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan satu', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan dua', 'is_correct' => false],
                ['option_key' => 'C', 'content' => 'Pilihan tiga', 'is_correct' => false],
                ['option_key' => 'D', 'content' => 'Pilihan empat', 'is_correct' => false],
            ],
            'errors' => [],
        ];

        $parser = new \App\Services\Questions\DocxQuestionParser();
        $map = new \ReflectionMethod($parser, 'mapSourceAnswerKey');
        $mapped = $map->invoke($parser, 'MULTIPLE_RESPONSE', 'Pernyataan 1 & 3', $question['options'], [], 2);
        $this->assertTrue($mapped['valid']);
        $question['options'] = $mapped['options'];

        $question = $apply->invoke($component, $question);

        $this->assertSame('MULTIPLE_RESPONSE', $question['question_type']);
        $this->assertSame('APPLIED_AUTOMATICALLY', $question['source_answer_key']['status']);
        $this->assertSame(['A', 'C'], collect($question['options'])
            ->filter(fn (array $option): bool => $option['is_correct'])
            ->pluck('option_key')->all());

        \Illuminate\Support\Facades\Cache::shouldReceive('put')->once();
        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        (new \ReflectionMethod($component, 'persistQuestionCache'))->invoke($component);
        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }

    public function test_preview_binds_grouped_true_false_keys_and_marks_item_valid(): void
    {
        \Illuminate\Support\Facades\Cache::shouldReceive('put')->once();

        $component = new QuestionDocxImport();
        $apply = new \ReflectionMethod($component, 'applyParsedAnswerKey');
        $question = [
            'source_number' => 4,
            'question_type' => 'TRUE_FALSE_GROUP',
            'stem' => 'Tentukan benar atau salah untuk setiap pernyataan.',
            'source_answer_key' => [
                'text' => 'B – B – S',
                'status' => 'APPLIED_AUTOMATICALLY',
            ],
            'statements' => [
                ['id' => 'sa', 'text' => 'Pernyataan pertama', 'is_true' => true],
                ['id' => 'sb', 'text' => 'Pernyataan kedua', 'is_true' => true],
                ['id' => 'sc', 'text' => 'Pernyataan ketiga', 'is_true' => false],
            ],
            'options' => [],
            'errors' => [],
        ];

        $parser = new \App\Services\Questions\DocxQuestionParser();
        $map = new \ReflectionMethod($parser, 'mapSourceAnswerKey');
        $mapped = $map->invoke($parser, 'TRUE_FALSE_GROUP', 'B – B – S', [], $question['statements'], null);
        $this->assertTrue($mapped['valid']);
        $question['statements'] = $mapped['statements'];

        $question = $apply->invoke($component, $question);
        $this->assertSame(['1', '1', '0'], array_column($question['statements'], 'is_true'));
        $this->assertSame('APPLIED_AUTOMATICALLY', $question['source_answer_key']['status']);
        $this->assertTrue($question['answer_key_confirmed']);

        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        (new \ReflectionMethod($component, 'persistQuestionCache'))->invoke($component);

        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }

    public function test_grouped_true_false_preview_normalizes_all_supported_key_formats_to_select_values(): void
    {
        $component = new QuestionDocxImport();
        $apply = new \ReflectionMethod($component, 'applyParsedAnswerKey');

        foreach ([
            [true, true, false],
            ['1', '1', '0'],
            ['BENAR', 'B', 'SALAH'],
            ['B', 'BENAR', 'S'],
        ] as $values) {
            $question = [
                'question_type' => 'TRUE_FALSE_GROUP',
                'source_answer_key' => [
                    'text' => 'B – B – S',
                    'status' => 'APPLIED_AUTOMATICALLY',
                ],
                'statements' => array_map(
                    static fn ($value, $index): array => [
                        'id' => 's' . ($index + 1),
                        'text' => 'Pernyataan ' . ($index + 1),
                        'is_true' => $value,
                    ],
                    $values,
                    array_keys($values)
                ),
                'options' => [],
                'errors' => [],
            ];

            $mapped = $apply->invoke($component, $question);

            $this->assertSame(['1', '1', '0'], array_column($mapped['statements'], 'is_true'));
            $this->assertTrue($mapped['answer_key_confirmed']);
        }
    }

    public function test_import_questions_persists_grouped_true_false_keys_for_draft_and_publish(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        foreach ([false, true] as $publishOnImport) {
            $sequence = $publishOnImport ? 5 : 4;
            $file = UploadedFile::fake()->createWithContent(
                'three-statements-' . $sequence . '.docx',
                'DOCX integration fixture ' . $sequence
            );
            $filePath = $file->getRealPath();
            $fileHash = hash_file('sha256', $filePath);
            $sourceRow = [
                'source_number' => $sequence,
                'source_locator' => ['sequence' => $sequence, 'kind' => 'paragraph', 'block_index' => $sequence],
                'question_type' => 'TRUE_FALSE_GROUP',
                'stem' => 'Tentukan benar atau salah untuk setiap pernyataan.',
                'difficulty' => 'MEDIUM',
                'options' => [],
                'statements' => [
                    ['id' => 's1', 'text' => 'Pernyataan pertama', 'is_true' => true],
                    ['id' => 's2', 'text' => 'Pernyataan kedua', 'is_true' => true],
                    ['id' => 's3', 'text' => 'Pernyataan ketiga', 'is_true' => false],
                ],
                'default_points' => 100,
                'explanation' => null,
                'answer_key_confirmed' => true,
                'source_answer_key' => ['text' => 'B – B – S', 'status' => 'APPLIED_AUTOMATICALLY'],
                'source_review_required' => false,
                'source_review_reasons' => [],
                'blocked_features' => [],
                'errors' => [],
                'included' => true,
            ];
            $previewRow = $sourceRow;
            $previewRow['statements'] = [
                ['id' => 's1', 'text' => 'Pernyataan pertama', 'is_true' => '1'],
                ['id' => 's2', 'text' => 'Pernyataan kedua', 'is_true' => '1'],
                ['id' => 's3', 'text' => 'Pernyataan ketiga', 'is_true' => '0'],
            ];
            $previewRow['publish_on_import'] = $publishOnImport;

            $parser = \Mockery::mock(DocxQuestionParser::class);
            $parser->shouldReceive('parse')
                ->once()
                ->with($filePath)
                ->andReturn([
                    'questions' => [$sourceRow],
                    'sections' => [],
                    'requires_section_split' => false,
                ]);
            $this->app->instance(DocxQuestionParser::class, $parser);

            $component = new QuestionDocxImport();
            $component->file = $file;
            $component->selectedAssignmentId = (string) $fixture['assignment']->id;
            $component->questionSummaries = [['publish_on_import' => $publishOnImport]];
            $component->hasPreview = true;

            (new \ReflectionProperty($component, 'questions'))->setValue($component, [$previewRow]);
            (new \ReflectionProperty($component, 'previewHash'))->setValue($component, $fileHash);
            (new \ReflectionProperty($component, 'previewAssignmentId'))->setValue(
                $component,
                (string) $fixture['assignment']->id
            );

            $existingQuestionIds = Question::query()->pluck('id')->all();

            // Exercise the same Livewire action wired to the teacher's "Simpan Semua Soal" button.
            $component->importQuestions();

            $question = Question::query()
                ->whereNotIn('id', $existingQuestionIds)
                ->sole();
            $version = QuestionVersion::query()
                ->where('question_id', $question->id)
                ->sole();
            $statementItems = data_get($version->metadata, 'statement_items');

            $this->assertSame(
                [true, true, false],
                array_column($statementItems, 'is_true'),
                'The persisted grouped answer key must retain B – B – S as true, true, false.'
            );
            $this->assertSame('TEACHER_CONFIRMED', data_get($version->metadata, 'answer_key_status'));
            $this->assertSame(
                $publishOnImport ? 'PUBLISHED' : 'DRAFT',
                $version->status,
                'The same save action must preserve the selected publish/draft disposition.'
            );
            $this->assertSame($version->status, $question->status);
        }
    }

    private function requireMySql8(): void
    {
        $this->assertSame('mysql', DB::getDriverName(), 'DOCX grouped-key persistence requires MySQL 8.');
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsString('8.', $version);
    }

    private function createGuruAssignment(): array
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $viewPermission = Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $role->permissions()->attach($permission->id);
        $role->permissions()->attach($viewPermission->id);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Import DOCX',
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
            'name' => 'V-A-DOCX-REVIEW',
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

        return compact('tenant', 'user', 'role', 'permission', 'profile', 'curriculum', 'phase', 'grade', 'year', 'semester', 'subject', 'rombel', 'assignment');
    }


    public function test_student_live_preview_opens_full_viewport_and_matches_student_exam_navigation(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $studentView = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $this->assertStringContainsString('Preview Tampilan Mobile', $view);
        $this->assertStringContainsString('Preview Tampilan Desktop', $view);
        $this->assertStringContainsString('data-student-preview-actions', $view);
        $this->assertStringContainsString('class="hidden lg:grid grid-cols-2 gap-2" data-student-preview-actions', $view);
        $this->assertStringContainsString('class="hidden lg:flex fixed inset-0 z-50 flex-col', $view);
        $this->assertStringNotContainsString('aria-label="Live Preview Tampilan Siswa"', $view);
        $this->assertStringContainsString('data-student-preview-modal', $view);
        $this->assertStringContainsString('fixed inset-0 z-50', $view);
        $this->assertStringContainsString('Tampilan Mobile (HP)', $view);
        $this->assertStringContainsString('Tampilan Desktop (PC)', $view);
        $this->assertStringContainsString('Tutup Preview', $view);
        $this->assertStringContainsString("width: 340px; min-width: 320px; max-width: 92vw; height: min(760px, 88vh); max-height: 88vh;", $view);
        $this->assertStringContainsString('style="{{ $previewDevice === \'mobile\' ?', $view);
        $this->assertStringContainsString('style="max-height: min(55vh, 360px); overflow-y: auto;"', $view);
        $this->assertStringNotContainsString('style="max-height: 56%; overflow-y: auto;"', $view);
        $this->assertStringContainsString('absolute bottom-full left-3 right-3 z-40 mb-2', $view);
        $this->assertStringContainsString('details class="relative z-30 shrink-0 px-3 pb-2" aria-label="Navigasi Nomor Soal" data-mobile-question-navigation', $view);
        $this->assertStringContainsString('data-mobile-question-navigation-trigger', $view);
        $this->assertStringContainsString('data-mobile-question-navigation-panel', $view);
        $this->assertStringNotContainsString('details class="absolute inset-x-3 bottom-2 top-2', $view);
        $this->assertStringContainsString('bottom-full left-3 right-3 z-40', $view);
        $this->assertStringContainsString('student-topbar flex min-h-[48px]', $view);
        $this->assertStringContainsString('absolute inset-x-0 bottom-14 z-20', $view);
        $this->assertStringContainsString('Daftar Nomor Soal', $view);
        $this->assertStringContainsString('aria-label="Tutup daftar nomor soal"', $view);
        $this->assertStringContainsString('w-full max-w-7xl', $view);
        foreach ([
            'student-topbar', 'CBT Madrasah', 'Sisa waktu', 'exam-font-controls',
            'exam-workspace', 'grid-cols-12', 'col-span-8', 'col-span-4',
            'question-media', 'question-stimulus', 'question-stem', 'question-math',
            'question-tables', 'question-input', 'preview_stem_media', 'preview_media',
            'MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE_GROUP', 'Pernyataan',
            'Sebelumnya', 'Ragu-Ragu', 'Berikutnya', 'Nomor soal &amp; navigasi',
            'grid grid-cols-5', 'wire:model.live="studentPreviewAnswers.',
            'data-mobile-question-navigation', 'data-mobile-question-navigation-panel',
        ] as $expected) {
            $this->assertStringContainsString($expected, $view);
        }
        foreach ([
            'id="exam-timer"', 'id="exam-font-controls"', 'id="question-stimulus"',
            'id="question-media"', 'id="question-input"', 'id="previous-button"',
            'id="next-button"', 'id="doubt-button"', 'id="question-nav"',
            'exam-mobile-actionbar', 'exam-workspace',
        ] as $expected) {
            $this->assertStringContainsString($expected, $studentView);
        }
        $this->assertStringContainsString('studentPreviewAnswers', $component);
        $this->assertStringContainsString('x-on:click="fontScale = \'sm\'"', $view);
        $this->assertStringContainsString('x-on:click="fontScale = \'base\'"', $view);
        $this->assertStringContainsString('x-on:click="fontScale = \'lg\'"', $view);
        $this->assertStringContainsString('x-bind:aria-pressed="fontScale === \'sm\'"', $view);
        $this->assertStringContainsString('x-bind:aria-pressed="fontScale === \'base\'"', $view);
        $this->assertStringContainsString('x-bind:aria-pressed="fontScale === \'lg\'"', $view);
        $this->assertStringContainsString("sm: '14px', base: '16px', lg: '19px'", $view);
        $this->assertStringContainsString('style="font-size:var(--exam-font-size, 16px)"', $view);
        $this->assertStringContainsString('studentPreviewFlaggedQuestions', $component);
        $this->assertStringContainsString('toggleStudentPreviewFlag', $component);

        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $livewireComponent = new QuestionDocxImport();
        (new \ReflectionProperty($livewireComponent, 'questions'))->setValue($livewireComponent, [
            ['stem' => 'Soal pertama'], ['stem' => 'Soal kedua'], ['stem' => 'Soal ketiga'],
        ]);
        $livewireComponent->openStudentPreview('mobile');
        $this->assertTrue($livewireComponent->studentPreviewModalOpen);
        $this->assertSame('mobile', $livewireComponent->previewDevice);
        $livewireComponent->setStudentPreviewDevice('desktop');
        $this->assertSame('desktop', $livewireComponent->previewDevice);
        $livewireComponent->toggleStudentPreviewFlag();
        $this->assertSame([0], $livewireComponent->studentPreviewFlaggedQuestions);
        $livewireComponent->toggleStudentPreviewFlag();
        $this->assertSame([], $livewireComponent->studentPreviewFlaggedQuestions);
        $livewireComponent->showQuestionInStudentPreview(2);
        $this->assertSame(2, $livewireComponent->previewActiveIndex);
        $livewireComponent->closeStudentPreview();
        $this->assertFalse($livewireComponent->studentPreviewModalOpen);
    }

    public function test_preview_view_exposes_contrasting_status_markers_and_sequential_review_navigation(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));

        $this->assertStringContainsString('data-review-status="{{ $needsReview ? \'needs_review\' : \'valid\' }}"', $view);
        $this->assertStringContainsString('border-rose-500 bg-rose-50/40', $view);
        $this->assertStringContainsString('bg-rose-600 text-white', $view);
        $this->assertStringContainsString('Perlu Cek', $view);
        $this->assertStringContainsString('border-emerald-200 bg-white', $view);
        $this->assertStringContainsString('bg-emerald-600 text-white', $view);
        $this->assertStringContainsString('data-docx-review-next', $view);
        $this->assertStringContainsString("=== 'MULTIPLE_RESPONSE' ? 'selected' : ''", $view);
        $this->assertStringContainsString('wire:key="docx-statement-{{ $index }}-{{ $statementIndex }}"', $view);
        $this->assertStringContainsString("@selected((string) (\$statement['is_true'] ?? '') === '1')", $view);
        $this->assertStringContainsString("@selected((string) (\$statement['is_true'] ?? '') === '0')", $view);
        $this->assertStringContainsString('scrollIntoView({ behavior: \'smooth\', block: \'center\' })', $view);
        $this->assertStringContainsString("'invalid' => \$reviewCount", $component);
        $this->assertStringContainsString("'valid' => \$validCount", $component);
    }
}
