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
use Livewire\Livewire;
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

    public function test_docx_option_preview_renders_plain_text_once_and_draft_banner_uses_html_emphasis(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertStringContainsString("@if(preg_match('/^[^:|]+:", $view);
        $this->assertStringContainsString('<x-questions.docx-option-content', $view);
        $this->assertStringContainsString('<strong>Syarat penyimpanan DRAFT:</strong>', $view);
        $this->assertStringNotContainsString('**Syarat penyimpanan DRAFT:**', $view);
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


    public function test_student_live_preview_controls_are_livewire_backed_and_render_font_sizes(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $this->assertStringContainsString('class="hidden lg:grid grid-cols-2 gap-2" data-student-preview-actions', $view);
        $this->assertStringContainsString('Layar Penuh', $view);
        $this->assertStringContainsString('data-student-preview-fullscreen', $view);
        $this->assertGreaterThan(
            strpos($view, 'Tampilan Desktop (PC)'),
            strpos($view, 'data-student-preview-fullscreen'),
            'Fullscreen control must follow the device controls.'
        );
        $this->assertLessThan(
            strpos($view, 'Tutup Preview'),
            strpos($view, 'data-student-preview-fullscreen'),
            'Fullscreen control must appear before the close control.'
        );
        $this->assertStringContainsString('document.documentElement.requestFullscreen()', $view);
        $this->assertStringContainsString('data-student-preview-close', $view);
        $this->assertStringContainsString('document.exitFullscreen()', $view);
        $this->assertStringContainsString("document.addEventListener('click', (event) => {", $view);
        $this->assertStringContainsString("document.addEventListener('fullscreenchange', syncStudentPreviewFullscreen)", $view);
        $this->assertStringContainsString('Promise.resolve(document.exitFullscreen()).catch', $view);
        $this->assertStringContainsString("event.key === 'Escape'", $view);
        $this->assertStringContainsString('width: 340px; min-width: 320px; max-width: 92vw; height: min(740px, calc(100vh - 115px)); max-height: calc(100vh - 115px);', $view);
        $this->assertStringContainsString('absolute bottom-full left-3 right-3 z-40 mb-2', $view);
        $this->assertStringContainsString('max-height: min(55vh, 360px); overflow-y: auto;', $view);
        $this->assertStringNotContainsString('x-data', $view);
        $this->assertStringContainsString('wire:click="setStudentPreviewFontScale(\'sm\')"', $view);
        $this->assertStringContainsString('wire:click="setStudentPreviewFontScale(\'base\')"', $view);
        $this->assertStringContainsString('wire:click="setStudentPreviewFontScale(\'lg\')"', $view);
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $component = new QuestionDocxImport();
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [
            ['source_number' => 1, 'stem' => 'Soal pertama'],
            ['source_number' => 2, 'stem' => 'Soal kedua'],
            ['source_number' => 3, 'stem' => 'Soal ketiga'],
        ]);

        $component->openStudentPreviewModal('mobile');
        $this->assertTrue($component->showStudentPreviewModal);
        $this->assertSame('mobile', $component->studentPreviewDevice);

        $component->openStudentPreviewModal('desktop');
        $this->assertTrue($component->showStudentPreviewModal);
        $this->assertSame('desktop', $component->studentPreviewDevice);

        $component->setStudentPreviewDevice('mobile');
        $this->assertSame('mobile', $component->studentPreviewDevice);

        $component->showQuestionInStudentPreview(2);
        $this->assertSame(2, $component->previewActiveIndex);

        foreach (['sm', 'base', 'lg'] as $scale) {
            $component->setStudentPreviewFontScale($scale);
            $this->assertSame($scale, $component->studentPreviewFontScale);
        }
        $this->assertStringContainsString("font-size:{{ \$studentPreviewFontScale === 'sm' ? '14px' : (\$studentPreviewFontScale === 'lg' ? '19px' : '16px') }}", $view);

        $component->closeStudentPreviewModal();
        $this->assertFalse($component->showStudentPreviewModal);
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
        $this->assertStringContainsString("wire:change=\"updateQuestionField({{ \$index }}, 'included', \$event.target.checked)\"", $view);
        $this->assertStringContainsString("@checked(!empty(\$question['included']))", $view);
        $this->assertStringContainsString("\$question['included'] ??= \$question['review_status'] === 'valid';", $component);
        $this->assertStringContainsString("if (empty(\$previewRow['included']))", $component);
    }


    public function test_livewire_upload_preview_hydration_and_save_persists_question_and_not_mapped_ledger(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $file = UploadedFile::fake()->createWithContent('livewire-cycle.docx', (string) file_get_contents(resource_path('templates/TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx')));
        $filePath = $file->getRealPath();
        $fileHash = hash_file('sha256', $filePath);
        $parser = \Mockery::mock(DocxQuestionParser::class);
        $parser->shouldReceive('parse')->twice()->andReturn([
            'total' => 3,
            'valid' => 2,
            'invalid' => 1,
            'file_sha256' => $fileHash,
            'questions' => [
                [
                'source_number' => 1,
                'source_locator' => ['sequence' => 1, 'kind' => 'paragraph', 'block_index' => 1],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'Berapakah hasil 2 + 2?',
                'difficulty' => 'MEDIUM',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Empat', 'is_correct' => false, 'source_fragments' => []],
                    ['option_key' => 'B', 'content' => 'Lima', 'is_correct' => false, 'source_fragments' => []],
                ],
                'statements' => [],
                'default_points' => 50,
                'explanation' => null,
                'answer_key_confirmed' => false,
                'source_answer_key' => ['text' => 'B', 'status' => 'DETECTED_NEEDS_TEACHER_CONFIRMATION'],
                'source_review_required' => false,
                'source_review_reasons' => [],
                'blocked_features' => [],
                'source_fragments' => [],
                'errors' => [],
            ],
                [
                'source_number' => 2,
                'source_locator' => ['sequence' => 2, 'kind' => 'paragraph', 'block_index' => 2],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'Berapakah hasil 3 + 4?',
                'difficulty' => 'MEDIUM',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Tujuh', 'is_correct' => false, 'source_fragments' => []],
                    ['option_key' => 'B', 'content' => 'Delapan', 'is_correct' => false, 'source_fragments' => []],
                ],
                'statements' => [],
                'default_points' => 50,
                'explanation' => null,
                'answer_key_confirmed' => false,
                'source_answer_key' => ['text' => 'A', 'status' => 'DETECTED_NEEDS_TEACHER_CONFIRMATION'],
                'source_review_required' => false,
                'source_review_reasons' => [],
                'blocked_features' => [],
                'source_fragments' => [],
                'errors' => [],
            ],
                [
                    'source_number' => 3,
                    'source_locator' => ['sequence' => 3, 'kind' => 'paragraph', 'block_index' => 3],
                    'question_type' => 'MULTIPLE_CHOICE',
                    'stem' => 'Soal ketiga belum memiliki kunci.',
                    'difficulty' => 'MEDIUM',
                    'options' => [
                        ['option_key' => 'A', 'content' => 'Opsi satu', 'is_correct' => false, 'source_fragments' => []],
                        ['option_key' => 'B', 'content' => 'Opsi dua', 'is_correct' => false, 'source_fragments' => []],
                    ],
                    'statements' => [],
                    'default_points' => 50,
                    'explanation' => null,
                    'answer_key_confirmed' => false,
                    'source_answer_key' => ['text' => null, 'status' => 'NOT_FOUND'],
                    'source_review_required' => true,
                    'source_review_reasons' => ['Kunci jawaban pilihan ganda belum ditemukan.'],
                    'blocked_features' => [],
                    'source_fragments' => [],
                    'errors' => ['Kunci jawaban pilihan ganda belum ditemukan.'],
                ],
            ],
            'sections' => [],
            'requires_section_split' => false,
            'excluded_content' => [],
        ]);
        $this->app->instance(DocxQuestionParser::class, $parser);

        $component = Livewire::test(QuestionDocxImport::class)
            ->set('file', $file)
            ->call('preview')
            ->assertHasNoErrors()
            ->assertSet('hasPreview', true)
            ->assertSet('summary.total', 3)
            // A second Livewire request invokes hydrate(), restoring protected
            // question payloads from the server-side batch cache.
            ->call('setStudentPreviewFontScale', 'lg')
            ->assertSet('studentPreviewFontScale', 'lg')
            ->assertSet('summary.total', 3);
        $includedRows = static fn (): array => (new \ReflectionProperty(QuestionDocxImport::class, 'questions'))
            ->getValue($component->instance());
        $this->assertTrue((bool) ($includedRows()[0]['included'] ?? false));
        $this->assertTrue((bool) ($includedRows()[1]['included'] ?? false));
        $this->assertFalse((bool) ($includedRows()[2]['included'] ?? false));
        $component->call('updateQuestionField', 0, 'included', false)->assertHasNoErrors();
        $this->assertFalse((bool) ($includedRows()[0]['included'] ?? false));
        $component->call('updateQuestionField', 0, 'included', true)->assertHasNoErrors();
        $component->call('updateQuestionField', 2, 'included', true)->assertHasNoErrors();
        $this->assertTrue((bool) ($includedRows()[2]['included'] ?? false));
        $component->call('updateQuestionField', 2, 'included', false)->assertHasNoErrors();
        $this->assertFalse((bool) ($includedRows()[2]['included'] ?? false));
        $batchToken = $component->instance()->batchToken;
        $cacheKey = 'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $batchToken;
        $cachedQuestions = \Illuminate\Support\Facades\Cache::get($cacheKey);
        $cachedQuestions[0]['mapping_cp_ids'] = [(string) \Illuminate\Support\Str::uuid()];
        $cachedQuestions[0]['mapping_manual'] = true;
        \Illuminate\Support\Facades\Cache::put($cacheKey, $cachedQuestions, now()->addMinutes(60));

        $component
            ->call('updateQuestionField', 0, 'publish_on_import', false)
            ->assertHasNoErrors()
            ->call('importQuestions')
            ->assertHasNoErrors()
            ->assertRedirect(route('teacher.questions.index'));

        $questions = Question::query()->orderBy('created_at')->get();
        $this->assertCount(2, $questions);
        $versions = QuestionVersion::query()->whereIn('question_id', $questions->pluck('id'))->get();
        $this->assertCount(2, $versions);
        $versionBySourceNumber = $versions->keyBy(
            fn (QuestionVersion $version): int => (int) data_get($version->metadata, 'source_question_number')
        );
        $firstVersion = $versionBySourceNumber->get(1);
        $secondVersion = $versionBySourceNumber->get(2);
        $this->assertNotNull($firstVersion);
        $this->assertNotNull($secondVersion);
        $this->assertSame(['B'], DB::table('question_options')->where('question_version_id', $firstVersion->id)
            ->where('is_correct', true)->orderBy('option_key')->pluck('option_key')->all());
        $this->assertSame(['A'], DB::table('question_options')->where('question_version_id', $secondVersion->id)
            ->where('is_correct', true)->orderBy('option_key')->pluck('option_key')->all());
        $this->assertSame('B', data_get($firstVersion->metadata, 'source_answer_key.text'));
        $this->assertSame('A', data_get($secondVersion->metadata, 'source_answer_key.text'));
        $this->assertSame(['DRAFT', 'PUBLISHED'], $questions->pluck('status')->sort()->values()->all());
        $this->assertSame(['DRAFT', 'PUBLISHED'], $versions->pluck('status')->sort()->values()->all());
        $mappingStates = $versions->map(fn (QuestionVersion $version): string =>
            (string) data_get($version->metadata, 'curriculum_mapping.status')
        )->sort()->values()->all();
        $this->assertSame(['NOT_MAPPED', 'PENDING_TEACHER'], $mappingStates);
        $pendingVersion = $versionBySourceNumber->get(1);
        $this->assertStringContainsString('curriculum.manage', (string) data_get($pendingVersion->metadata, 'curriculum_mapping.message'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')
            ->whereIn('question_version_id', $versions->pluck('id'))->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')
            ->whereIn('question_version_id', $versions->pluck('id'))->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')
            ->whereIn('question_version_id', $versions->pluck('id'))->count());

        $batch = DB::table('question_docx_import_batches')->sole();
        $items = DB::table('question_docx_import_items')->where('batch_id', $batch->id)->orderBy('source_sequence')->get();
        $this->assertSame($fileHash, $batch->file_sha256);
        $this->assertSame(2, (int) $batch->imported_count);
        $this->assertCount(2, $items);
        $this->assertSame($questions->pluck('id')->map('strval')->sort()->values()->all(),
            $items->pluck('question_id')->map('strval')->sort()->values()->all());
        $this->assertSame(['DRAFT_BY_CHOICE', 'PUBLISHED_READY'], $items->pluck('state')->all());
        $this->assertSame(2, DB::table('question_docx_import_items')->count());
    }

    public function test_livewire_import_rolls_back_question_version_batch_and_ledger_when_batch_insert_fails(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $file = UploadedFile::fake()->createWithContent('livewire-rollback.docx', (string) file_get_contents(resource_path('templates/TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx')));
        $filePath = $file->getRealPath();
        $fileHash = hash_file('sha256', $filePath);
        $parser = \Mockery::mock(DocxQuestionParser::class);
        $parser->shouldReceive('parse')->twice()->andReturn([
            'total' => 1,
            'valid' => 1,
            'invalid' => 0,
            'file_sha256' => $fileHash,
            'questions' => [[
                'source_number' => 1,
                'source_locator' => ['sequence' => 1, 'kind' => 'paragraph', 'block_index' => 1],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'Berapakah hasil 3 + 4?',
                'difficulty' => 'MEDIUM',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Tujuh', 'is_correct' => true, 'source_fragments' => []],
                    ['option_key' => 'B', 'content' => 'Delapan', 'is_correct' => false, 'source_fragments' => []],
                ],
                'statements' => [],
                'default_points' => 100,
                'explanation' => null,
                'answer_key_confirmed' => true,
                'source_answer_key' => ['text' => 'A', 'status' => 'APPLIED_AUTOMATICALLY'],
                'source_review_required' => false,
                'source_review_reasons' => [],
                'blocked_features' => [],
                'source_fragments' => [],
                'errors' => [],
            ]],
            'sections' => [],
            'requires_section_split' => false,
            'excluded_content' => [],
        ]);
        $this->app->instance(DocxQuestionParser::class, $parser);

        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$armed): void {
            $sql = strtolower(ltrim($query->sql));
            if ($armed && str_starts_with($sql, 'insert') && str_contains($sql, 'question_docx_import_batches')) {
                $armed = false;
                throw new \RuntimeException('Injected failure after import rows, at batch insert.');
            }
        });

        $component = Livewire::test(QuestionDocxImport::class)
            ->set('file', $file)
            ->call('preview')
            ->assertHasNoErrors()
            ->call('updateQuestionField', 0, 'publish_on_import', false)
            ->assertHasNoErrors();

        try {
            $component->call('importQuestions');
            $this->fail('The injected batch insert failure must escape the importer.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Injected failure after import rows, at batch insert.', $exception->getMessage());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'QUESTION_IMPORTED_FROM_DOCX')->count());
    }

    public function test_curriculum_mapping_authorization_and_preview_share_the_strict_validated_registry(): void
    {
        $componentSource = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $serviceSource = file_get_contents(app_path('Services/TeacherPortal/QuestionVersionCurriculumMappingService.php'));
        $importerSource = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));

        $this->assertStringContainsString('validatedOptionsForAssignment($assignment)', $componentSource);
        $this->assertStringContainsString('resolveValidated($assignment', $componentSource);
        $this->assertStringContainsString("hasPermission('curriculum.manage')", $serviceSource);
        $this->assertStringContainsString('throw new AuthorizationException(', $serviceSource);
        $this->assertStringContainsString('catch (AuthorizationException $exception)', $importerSource);
        $this->assertStringContainsString("'status' => \$mappingStatus", $importerSource);
    }

}
