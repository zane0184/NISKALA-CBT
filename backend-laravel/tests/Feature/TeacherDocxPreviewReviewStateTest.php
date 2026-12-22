<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\CurriculumReferenceSource;
use App\Models\LearningOutcomeStructureMapping;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Questions\DocxQuestionParser;
use App\Services\Questions\DocxQuestionDraftImporter;
use App\Services\Questions\DocxQuestionMediaExtractor;
use Illuminate\Support\Facades\Storage;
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
        // The application seeds shared RBAC roles/permissions before feature
        // tests on the MySQL CI database. Reuse those canonical records rather
        // than inserting duplicate unique names in this fixture.
        $role = Role::firstOrCreate(
            ['name' => 'GURU'],
            ['label' => 'Guru']
        );
        $permission = Permission::firstOrCreate(
            ['name' => 'question.manage'],
            ['label' => 'Kelola Bank Soal']
        );
        $viewPermission = Permission::firstOrCreate(
            ['name' => 'question.view'],
            ['label' => 'Lihat Bank Soal']
        );
        $role->permissions()->syncWithoutDetaching([$permission->id, $viewPermission->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        // NIK is globally unique across tenants in the MySQL schema.
        // Generate a valid 16-digit fixture identifier so repeated helper
        // invocations in this test suite cannot collide.
        $fixtureNik = (string) random_int(1000000000000000, 9999999999999999);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => $fixtureNik,
            'employee_identifier' => $fixtureNik,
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
        $this->assertStringContainsString('harus dilengkapi berpasangan', (string) data_get($pendingVersion->metadata, 'curriculum_mapping.message'));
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


    /**
     * Creates a synthetic, test-only official curriculum registry and assignment
     * projections. No production curriculum source or migration is modified.
     */
    private function seedDocxCurriculumMapping(array $fixture, bool $createAssignmentOutcomes = true, string $phaseCode = 'B', bool $deferredAssignment = false): array
    {
        $tenant = $fixture['tenant'];
        $user = $fixture['user'];
        $assignment = $fixture['assignment'];

        $permission = Permission::firstOrCreate(
            ['name' => 'curriculum.manage'],
            ['label' => 'Kelola Pemetaan Kurikulum']
        );
        $fixture['role']->permissions()->syncWithoutDetaching([$permission->id]);

        $payload = json_encode([
            'fixture' => 'Synthetic DOCX mapping test only; not an official government artifact.',
            'tenant' => $tenant->id,
            'subject' => $fixture['subject']->id,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $checksum = hash('sha256', $payload);
        $source = CurriculumReferenceSource::create([
            'tenant_id' => $tenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'DOCX-MAPPING-TEST-ONLY',
            'title' => 'Synthetic curriculum fixture; not government provenance',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:docx-mapping',
            'checksum_sha256' => $checksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);

        $curriculum = MultiCurriculum::create([
            'tenant_id' => $tenant->id,
            'code' => 'DOCX-TEST-' . strtoupper(substr((string) $tenant->id, 0, 8)),
            'name' => 'Synthetic DOCX mapping curriculum',
            'status' => 'ACTIVE',
        ]);
        $version = MultiCurriculumVersion::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'DOCX-TEST-1',
            'title' => 'Synthetic DOCX mapping version',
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
            'code' => strtoupper($phaseCode),
            'title' => 'Fase ' . strtoupper($phaseCode) . ' (fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $subjectNode = MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'parent_id' => $phase->id,
            'node_type' => 'SUBJECT',
            'code' => 'DOCX-' . strtoupper(substr((string) $fixture['subject']->id, 0, 8)),
            'title' => 'Matematika (fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $frameworkNodes = [];
        foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $role) {
            $frameworkNodes[$role] = MultiCurriculumStructure::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phase->id,
                'node_type' => $role,
                'code' => 'DOCX-' . $role,
                'title' => 'Synthetic ' . $role,
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'is_official' => true,
                'is_editable' => false,
            ]);
        }

        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);

        // Keep the relational grade/phase fixture aligned with the captured
        // assignment snapshot for each A/B/C scenario. The resolver validates
        // both the captured official phase and grade context.
        $fixtureGradeLevel = match (strtoupper($phaseCode)) {
            'A' => 2,
            'B' => 4,
            'C' => 6,
            default => 5,
        };
        $fixture['phase']->forceFill(['code' => 'FASE_' . strtoupper($phaseCode)])->save();
        $fixture['grade']->forceFill(['level' => $fixtureGradeLevel])->save();

        $assignment->forceFill([
            'tenant_curriculum_registration_id' => $deferredAssignment ? null : $registration->id,
            'multi_curriculum_version_id' => $deferredAssignment ? null : $version->id,
            'curriculum_owner_id' => $deferredAssignment ? null : $registration->curriculum_owner_id,
            'curriculum_context_snapshot' => [
                'status' => $deferredAssignment ? 'DEFERRED' : 'ACTIVE',
                'phase' => ['code' => strtoupper($phaseCode)],
                'grade' => ['level' => match (strtoupper($phaseCode)) { 'A' => 2, 'B' => 4, 'C' => 6, default => 5 }],
                'curriculum_version_id' => $version->id,
                'curriculum_owner_id' => $registration->curriculum_owner_id,
                'subject' => ['official_structure_id' => $subjectNode->id],
            ],
        ])->save();

        $makeCp = function (string $code) use ($tenant, $version, $subjectNode, $source, $checksum): MultiLearningOutcome {
            return MultiLearningOutcome::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'multi_curriculum_structure_id' => $subjectNode->id,
                'code' => $code,
                'outcome_type' => 'CP',
                'description' => 'Synthetic CP ' . $code,
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'source_checksum' => $checksum,
                'is_official' => true,
                'is_editable' => false,
            ]);
        };
        $cp = $makeCp('CP-DOCX-VALID');
        $otherCp = $makeCp('CP-DOCX-OTHER');

        $makeOutcome = function (
            string $type,
            string $code,
            string $parentCpId,
            ?string $parentTpId = null
) use ($tenant, $user, $assignment, $registration, $version, $subjectNode, $frameworkNodes, $deferredAssignment): TenantLearningOutcome {
            $outcome = TenantLearningOutcome::create([
                'tenant_id' => $tenant->id,
                'tenant_curriculum_registration_id' => $deferredAssignment ? null : $registration->id,
                'multi_curriculum_version_id' => $version->id,
                'curriculum_owner_id' => $registration->curriculum_owner_id,
                'subject_id' => $assignment->subject_id,
                'multi_curriculum_structure_id' => $subjectNode->id,
                'teacher_subject_assignment_id' => $assignment->id,
                'academic_year_id' => $assignment->academic_year_id,
                'semester_id' => $assignment->semester_id,
                'parent_cp_id' => $parentCpId,
                'parent_tp_id' => $parentTpId,
                'outcome_type' => $type,
                'code' => $code,
                'title' => 'Synthetic ' . $type . ' ' . $code,
                'description' => 'Assignment-bound synthetic outcome',
                'sequence_number' => 1,
                'is_current' => true,
                'status' => 'PUBLISHED',
                'author_user_id' => $user->id,
                'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
            ]);

            // The canonical structure-mapping table requires a non-null
            // registration tuple matching teacher_subject_assignments. A
            // DEFERRED assignment has NULL registration/version/owner columns,
            // so it cannot legally own these mapping rows under the existing FK.
            // Keep this fixture honest: do not bypass or weaken that constraint.
            if (!$deferredAssignment) {
                foreach ($frameworkNodes as $role => $node) {
                    LearningOutcomeStructureMapping::create([
                        'tenant_id' => $tenant->id,
                        'tenant_learning_outcome_id' => $outcome->id,
                        'teacher_subject_assignment_id' => $assignment->id,
                        'tenant_curriculum_registration_id' => $registration->id,
                        'multi_curriculum_version_id' => $version->id,
                        'curriculum_owner_id' => $registration->curriculum_owner_id,
                        'multi_curriculum_structure_id' => $node->id,
                        'mapping_role' => $role,
                        'weight' => 1,
                        'created_by' => $user->id,
                        'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
                    ]);
                }
            }

            return $outcome;
        };

        $tp = null;
        $atp = null;
        if ($createAssignmentOutcomes) {
            $tp = $makeOutcome('TP', 'TP-DOCX-VALID', $cp->id);
            $atp = $makeOutcome('ATP', 'ATP-DOCX-VALID', $cp->id, $tp->id);
        }

        return compact('source', 'curriculum', 'version', 'registration', 'subjectNode', 'frameworkNodes', 'cp', 'otherCp', 'tp', 'atp');
    }

    private function docxDraftRow(array $mapping = [], bool $withImage = false): array
    {
        $row = [
            'included' => true,
            'source_number' => 1,
            'source_locator' => ['sequence' => 1, 'kind' => 'paragraph', 'block_index' => 1],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah hasil dua ditambah dua?',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Empat', 'is_correct' => true, 'source_fragments' => []],
                ['option_key' => 'B', 'content' => 'Lima', 'is_correct' => false, 'source_fragments' => []],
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
            'mapping_manual' => true,
            'mapping_cp_ids' => $mapping['cp_ids'] ?? [],
            'mapping_outcome_ids' => $mapping['outcome_ids'] ?? [],
        ];

        if ($withImage) {
            $row['source_fragments'] = [[
                'kind' => 'IMAGE_REFERENCE',
                'relationship_id' => 'rIdDocxImage1',
                'target' => 'word/media/image1.png',
                'relationship_resolved' => true,
                'media_valid' => true,
            ]];
        }

        return $row;
    }

    private function importDocxRows(array $fixture, array $rows, string $suffix, array $publishSequences = []): array
    {
        return app(DocxQuestionDraftImporter::class)->import(
            $rows,
            hash('sha256', 'docx-mapping-test-' . $suffix . '-' . (string) \Illuminate\Support\Str::uuid()),
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            $publishSequences,
            false
        );
    }

    private function draftVersionFromImport(array $result): QuestionVersion
    {
        return QuestionVersion::query()
            ->whereIn('question_id', $result['question_ids'])
            ->sole();
    }

    public function test_docx_preview_auto_fills_confident_validated_cp_and_tp_atp_choices(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $mapping['cp']->update(['description' => 'Ibadah fikih bersuci wudhu dan shalat']);
        $mapping['tp']->update(['title' => 'Memahami tata cara wudhu dalam ibadah']);
        $mapping['atp']->update(['title' => 'Mempraktikkan tahapan wudhu dengan benar']);
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 15,
            'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $questions = (new \ReflectionProperty($component, 'questions'))->getValue($component);
        $this->assertSame([(string) $mapping['cp']->id], $questions[0]['mapping_cp_ids']);
        $this->assertSame((string) $mapping['cp']->id, $component->mappingCpSelections[0]);
        $this->assertContains($component->mappingOutcomeSelections[0], [
            (string) $mapping['tp']->id,
            (string) $mapping['atp']->id,
        ]);
        $this->assertSame([$component->mappingOutcomeSelections[0]], $questions[0]['mapping_outcome_ids']);
        $this->assertSame('AUTO_MAPPED', $questions[0]['mapping_status']);
    }

    public function test_docx_preview_expired_batch_clears_all_derived_review_and_mapping_state(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        $component->previewAssignmentId = (string) $fixture['assignment']->id;
        $component->previewHash = hash('sha256', 'expired-docx-preview');
        $component->hasPreview = true;
        $component->requiresSectionSplit = true;
        $component->selectedSection = 'Bagian A';
        $component->batchToken = (string) \\Illuminate\\Support\\Str::random(64);
        $cacheKey = 'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $component->batchToken;
        \\Illuminate\\Support\\Facades\\Cache::forget($cacheKey);

        $component->mappingCpSelections = [0 => (string) \\Illuminate\\Support\\Str::uuid()];
        $component->mappingOutcomeSelections = [0 => (string) \\Illuminate\\Support\\Str::uuid()];
        $component->curriculumCpOptions = [['id' => (string) \\Illuminate\\Support\\Str::uuid(), 'label' => 'CP stale']];
        $component->curriculumOutcomeOptions = [[
            'id' => (string) \\Illuminate\\Support\\Str::uuid(),
            'parent_cp_id' => (string) \\Illuminate\\Support\\Str::uuid(),
            'label' => 'TP stale',
        ]];
        $component->questionSummaries = [['index' => 0, 'status' => 'Valid Awal']];
        $component->summary = ['total' => 1, 'valid' => 1, 'invalid' => 0];
        $component->sections = [['title' => 'Bagian A']];

        $component->hydrate();

        $this->assertNull($component->batchToken);
        $this->assertFalse($component->hasPreview);
        $this->assertNull($component->previewHash);
        $this->assertNull($component->previewAssignmentId);
        $this->assertFalse($component->requiresSectionSplit);
        $this->assertNull($component->selectedSection);
        $this->assertSame([], $component->mappingCpSelections);
        $this->assertSame([], $component->mappingOutcomeSelections);
        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame([], $component->questionSummaries);
        $this->assertSame([], $component->summary);
        $this->assertSame([], $component->sections);
        $this->assertStringContainsString('Masa penyimpanan preview', (string) $component->batchCacheWarning);
    }

    public function test_docx_preview_hydrate_restores_auto_mapping_dropdowns_and_valid_manual_choices(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $mapping['cp']->update(['description' => 'Ibadah fikih bersuci wudhu dan shalat']);
        $mapping['tp']->update(['title' => 'Memahami tata cara wudhu dalam ibadah']);
        $mapping['atp']->update(['title' => 'Mempraktikkan tahapan wudhu dengan benar']);
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        $component->previewAssignmentId = (string) $fixture['assignment']->id;
        $component->hasPreview = true;
        $component->batchToken = (string) \Illuminate\Support\Str::random(64);
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 15,
            'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $this->assertSame((string) $mapping['cp']->id, $component->mappingCpSelections[0]);
        $this->assertContains($component->mappingOutcomeSelections[0], [
            (string) $mapping['tp']->id,
            (string) $mapping['atp']->id,
        ]);
        $selectedOutcomeOption = collect($component->curriculumOutcomeOptions)->first(
            fn (array $option): bool => (string) $option['id'] === $component->mappingOutcomeSelections[0]
        );
        $this->assertSame((string) $mapping['cp']->id, (string) ($selectedOutcomeOption['parent_cp_id'] ?? ''));

        // Simulate a subsequent Livewire request with dropdown properties
        // absent/stale while the canonical question cache is intact.
        $component->mappingCpSelections = [];
        $component->mappingOutcomeSelections = [];
        $component->hydrate();

        $this->assertSame((string) $mapping['cp']->id, $component->mappingCpSelections[0]);
        $this->assertContains($component->mappingOutcomeSelections[0], [
            (string) $mapping['tp']->id,
            (string) $mapping['atp']->id,
        ]);
        $questionProperty = new \ReflectionProperty($component, 'questions');
        $restoredQuestions = $questionProperty->getValue($component);
        $this->assertSame([(string) $mapping['cp']->id], $restoredQuestions[0]['mapping_cp_ids']);

        // A valid teacher selection remains authoritative across cache restore.
        $restoredQuestions[0]['mapping_manual'] = true;
        $restoredQuestions[0]['mapping_cp_ids'] = [(string) $mapping['cp']->id];
        $restoredQuestions[0]['mapping_outcome_ids'] = [(string) $mapping['tp']->id];
        $questionProperty->setValue($component, $restoredQuestions);
        \Illuminate\Support\Facades\Cache::put(
            'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $component->batchToken,
            $restoredQuestions,
            now()->addMinutes(60)
        );
        $component->mappingCpSelections = [];
        $component->mappingOutcomeSelections = [];
        $component->hydrate();

        $this->assertSame((string) $mapping['cp']->id, $component->mappingCpSelections[0]);
        $this->assertSame((string) $mapping['tp']->id, $component->mappingOutcomeSelections[0]);
        $this->assertSame([(string) $mapping['tp']->id], $questionProperty->getValue($component)[0]['mapping_outcome_ids']);

        // An invalid manual CP must not be displayed as a valid dropdown choice,
        // but its unresolved intent must survive hydration so the importer records
        // a partial mapping as PENDING_TEACHER rather than NOT_MAPPED.
        $invalidCpId = (string) \Illuminate\Support\Str::uuid();
        $restoredQuestions[0]['mapping_cp_ids'] = [$invalidCpId];
        $restoredQuestions[0]['mapping_outcome_ids'] = [];
        $restoredQuestions[0]['mapping_manual'] = true;
        $questionProperty->setValue($component, $restoredQuestions);
        \Illuminate\Support\Facades\Cache::put(
            'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $component->batchToken,
            $restoredQuestions,
            now()->addMinutes(60)
        );
        $component->mappingCpSelections = [];
        $component->mappingOutcomeSelections = [];
        $component->hydrate();

        $this->assertSame('', $component->mappingCpSelections[0]);
        $this->assertSame('', $component->mappingOutcomeSelections[0]);
        $this->assertSame([$invalidCpId], $questionProperty->getValue($component)[0]['mapping_cp_ids']);
        $this->assertSame([], $questionProperty->getValue($component)[0]['mapping_outcome_ids']);
    }

    public function test_validated_registry_exposes_assignment_bound_tp_atp_options_for_active_assignment(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $options = app(\App\Services\Questions\CurriculumAutoMappingResolver::class)
            ->validatedOptionsForAssignment($fixture['assignment']);

        $this->assertNotEmpty($options['cp_options']);
        $this->assertNotEmpty($options['outcome_options']);
        $this->assertContains((string) $mapping['tp']->id, collect($options['outcome_options'])->pluck('id')->map('strval')->all());
        $this->assertContains((string) $mapping['atp']->id, collect($options['outcome_options'])->pluck('id')->map('strval')->all());
        foreach ($options['outcome_options'] as $outcome) {
            $this->assertSame((string) $mapping['cp']->id, (string) $outcome['parent_cp_id']);
        }
    }

    public function test_deferred_assignment_recovers_unique_context_but_fails_closed_without_fk_valid_structure_mappings(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture, true, 'B', true);
        $contextService = app(\App\Services\TeacherPortal\TeacherCurriculumContextService::class);
        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);

        $context = $contextService->forAssignment($fixture['assignment']);
        $this->assertSame((string) $mapping['registration']->id, (string) $context['registration_id']);

        // DEFERRED assignment rows have NULL registration/version/owner columns.
        // tlosm_assignment_scope_fk requires a non-null matching tuple, so
        // assignment-bound structure provenance cannot exist for this record.
        // The resolver must not expose TP/ATP without those provenance rows.
        $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
        $this->assertSame([], $options['cp_options']);
        $this->assertSame([], $options['outcome_options']);

        // The registration table's uniq_tenant_curr_ver_reg constraint makes
        // two registrations for the same tenant/version unrepresentable. Verify
        // the unique row remains stable instead of trying to seed an impossible
        // ambiguous state that MySQL correctly rejects.
        $registrationCount = TenantCurriculumRegistration::query()
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('multi_curriculum_version_id', $mapping['version']->id)
            ->count();
        $this->assertSame(1, $registrationCount);
        $stableContext = $contextService->forAssignment($fixture['assignment']);
        $this->assertSame((string) $mapping['registration']->id, (string) $stableContext['registration_id']);
    }

    public function test_empty_or_unmapped_assignment_registry_fails_closed_without_dropdown_fallback(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->seedDocxCurriculumMapping($fixture, false);
        $this->actingAs($fixture['user']);

        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
        $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
        $this->assertSame([], $options['cp_options']);
        $this->assertSame([], $options['outcome_options']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 1,
            'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame('', $component->mappingCpSelections[0]);
        $this->assertSame('', $component->mappingOutcomeSelections[0]);
        $emptyQuestion = (new \ReflectionProperty($component, 'questions'))->getValue($component);
        $this->assertSame('NOT_MAPPED', $emptyQuestion[0]['mapping_status']);
    }

    public function test_livewire_docx_parse_preview_populates_validated_cp_and_tp_atp_dropdown_state(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $mapping['cp']->update(['description' => 'Ibadah fikih bersuci wudhu dan shalat']);
        $mapping['tp']->update(['title' => 'Memahami tata cara wudhu dalam ibadah']);
        $mapping['atp']->update(['title' => 'Mempraktikkan tahapan wudhu dengan benar']);
        $this->actingAs($fixture['user']);

        $file = UploadedFile::fake()->createWithContent(
            'preview-auto-mapping.docx',
            (string) file_get_contents(resource_path('templates/TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx'))
        );
        $fileHash = hash_file('sha256', $file->getRealPath());
        $parser = \Mockery::mock(DocxQuestionParser::class);
        $parser->shouldReceive('parse')->once()->andReturn([
            'total' => 1,
            'valid' => 1,
            'invalid' => 0,
            'file_sha256' => $fileHash,
            'excluded_content' => [],
            'sections' => [],
            'requires_section_split' => false,
            'questions' => [[
                'source_number' => 1,
                'source_locator' => ['sequence' => 1, 'kind' => 'paragraph', 'block_index' => 1],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
                'difficulty' => 'MEDIUM',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Membersihkan anggota wudhu', 'is_correct' => true, 'source_fragments' => []],
                    ['option_key' => 'B', 'content' => 'Meninggalkan bersuci', 'is_correct' => false, 'source_fragments' => []],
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
        ]);
        $this->app->instance(DocxQuestionParser::class, $parser);

        $component = Livewire::test(QuestionDocxImport::class)
            ->set('selectedAssignmentId', (string) $fixture['assignment']->id)
            ->set('file', $file)
            ->call('preview')
            ->assertSet('hasPreview', true)
            ->assertSet('mappingCpSelections.0', (string) $mapping['cp']->id);

        $this->assertContains($component->get('mappingOutcomeSelections.0'), [
            (string) $mapping['tp']->id,
            (string) $mapping['atp']->id,
        ]);
    }

    public function test_docx_auto_mapping_and_bulk_import_support_registered_assignment_for_all_phases(): void
    {
        foreach (['A', 'B', 'C'] as $phaseCode) {
            $fixture = $this->createGuruAssignment();
            // Official assignment-scoped structure mappings require a
            // matching non-null registration under the MySQL composite FK.
            // Exercise the fully registered path for positive auto-mapping;
            // DEFERRED assignments remain fail-closed until registration.
            $mapping = $this->seedDocxCurriculumMapping($fixture, true, $phaseCode, false);

            $mapping['cp']->update(['description' => 'Ibadah fikih bersuci wudhu dan shalat']);
            $mapping['tp']->update(['title' => 'Memahami tata cara wudhu dalam ibadah']);
            $mapping['atp']->update(['title' => 'Mempraktikkan tahapan wudhu dengan benar']);
            $this->actingAs($fixture['user']);

            // Authentication setup may bind the user's tenant after fixture
            // creation. Reassert the assignment tenant at the last boundary
            // before any tenant-scoped resolver or relationship read.
            $tenantContext = new TenantContext();
            $tenantContext->setTenantId((string) $fixture['tenant']->id);
            $this->app->instance(TenantContext::class, $tenantContext);

            $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
            $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
            $cpRecord = MultiLearningOutcome::query()->with('source')->find($mapping['cp']->id);
            $subjectRecord = MultiCurriculumStructure::query()->find($mapping['subjectNode']->id);
            $parentPhaseRecord = $subjectRecord?->parent_id
                ? MultiCurriculumStructure::query()->find($subjectRecord->parent_id)
                : null;
            $resolverContext = app(\App\Services\TeacherPortal\TeacherCurriculumContextService::class)->forAssignment($fixture['assignment']);
            $expectedCpQuery = \App\Models\MultiLearningOutcome::query()
                ->where('tenant_id', (string) $mapping['registration']->curriculum_owner_id)
                ->where('multi_curriculum_version_id', (string) $mapping['registration']->multi_curriculum_version_id)
                ->where('multi_curriculum_structure_id', (string) $mapping['subjectNode']->id)
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false);
            $expectedOutcomeQuery = TenantLearningOutcome::withoutGlobalScopes()
                ->where('tenant_id', (string) $fixture['assignment']->tenant_id)
                ->where('subject_id', (string) $fixture['assignment']->subject_id)
                ->where('teacher_subject_assignment_id', (string) $fixture['assignment']->id)
                ->where(fn ($query) => $query
                    ->where('tenant_curriculum_registration_id', (string) $mapping['registration']->id)
                    ->orWhereNull('tenant_curriculum_registration_id'))
                ->where('multi_curriculum_version_id', (string) $mapping['registration']->multi_curriculum_version_id)
                ->where('curriculum_owner_id', (string) $mapping['registration']->curriculum_owner_id)
                ->whereIn('parent_cp_id', [(string) $mapping['cp']->id, (string) $mapping['otherCp']->id])
                ->whereIn('outcome_type', ['TP', 'ATP'])
                ->where('status', 'PUBLISHED')
                ->where('is_current', true)
                ->where('multi_curriculum_structure_id', (string) $mapping['subjectNode']->id);
            $diagnostic = [
                'phase_iteration' => $phaseCode,
                'preflight' => [
                    'subject_structure_matches_resolver_query' => \App\Models\MultiCurriculumStructure::query()
                        ->whereKey($mapping['subjectNode']->id)
                        ->where('tenant_id', (string) $mapping['registration']->curriculum_owner_id)
                        ->where('multi_curriculum_version_id', (string) $mapping['registration']->multi_curriculum_version_id)
                        ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->where('is_editable', false)
                        ->exists(),
                    'phase_matches_resolver_query' => \App\Models\MultiCurriculumStructure::query()
                        ->whereKey($mapping['subjectNode']->parent_id)
                        ->where('tenant_id', (string) $mapping['registration']->curriculum_owner_id)
                        ->where('multi_curriculum_version_id', (string) $mapping['registration']->multi_curriculum_version_id)
                        ->where('node_type', 'PHASE')
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->exists(),
                    'cp_count_matching_resolver_query' => (clone $expectedCpQuery)->count(),
                    'assignment_outcome_count_matching_resolver_query' => (clone $expectedOutcomeQuery)->count(),
                    'mapping_raw_count' => DB::table('tenant_learning_outcome_structure_mappings')
                        ->whereIn('tenant_learning_outcome_id', [(string) $mapping['tp']->id, (string) $mapping['atp']->id])
                        ->count(),
                    'mapping_raw_rows' => DB::table('tenant_learning_outcome_structure_mappings')
                        ->whereIn('tenant_learning_outcome_id', [(string) $mapping['tp']->id, (string) $mapping['atp']->id])
                        ->get(['tenant_id', 'tenant_learning_outcome_id', 'teacher_subject_assignment_id', 'tenant_curriculum_registration_id', 'multi_curriculum_version_id', 'curriculum_owner_id', 'multi_curriculum_structure_id', 'mapping_role'])
                        ->map(fn ($row) => (array) $row)->all(),
                    'mapping_unscoped_model_count' => LearningOutcomeStructureMapping::withoutGlobalScopes()
                        ->whereIn('tenant_learning_outcome_id', [(string) $mapping['tp']->id, (string) $mapping['atp']->id])
                        ->count(),
                    'mapping_scoped_model_count' => LearningOutcomeStructureMapping::query()
                        ->whereIn('tenant_learning_outcome_id', [(string) $mapping['tp']->id, (string) $mapping['atp']->id])
                        ->count(),
                    'tenant_context_id' => app(TenantContext::class)->getTenantId(),
                    'assignment_outcomes' => (clone $expectedOutcomeQuery)->with(['parentCp', 'structureMappings.structure.source'])->get()->map(fn ($row) => [
                        'id' => (string) $row->id,
                        'type' => $row->outcome_type,
                        'registration_id' => (string) $row->tenant_curriculum_registration_id,
                        'parent_cp_id' => (string) $row->parent_cp_id,
                        'parent_cp_exists' => $row->parentCp !== null,
                        'structure_mapping_count' => $row->structureMappings->count(),
                        'mapping_roles' => $row->structureMappings->pluck('mapping_role')->unique()->values()->all(),
                        'mappings' => $row->structureMappings->map(fn ($mappingRow) => [
                            'role' => $mappingRow->mapping_role,
                            'node_exists' => $mappingRow->structure !== null,
                            'node_tenant_matches' => $mappingRow->structure && (string) $mappingRow->structure->tenant_id === (string) $mappingRow->tenant_id,
                            'node_version_matches' => $mappingRow->structure && (string) $mappingRow->structure->multi_curriculum_version_id === (string) $mappingRow->multi_curriculum_version_id,
                            'node_official' => (bool) $mappingRow->structure?->is_official,
                            'node_editable' => (bool) $mappingRow->structure?->is_editable,
                            'source_status' => $mappingRow->structure?->source?->verification_status,
                        ])->all(),
                    ])->all(),
                    'cp_matching_rows' => (clone $expectedCpQuery)->with('source')->get()->map(fn ($row) => [
                        'id' => (string) $row->id,
                        'deleted_at' => $row->deleted_at?->toISOString(),
                        'source_loaded' => $row->source !== null,
                        'source_tenant_matches' => $row->source && (string) $row->source->tenant_id === (string) $row->tenant_id,
                        'source_verified' => $row->source?->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED',
                        'source_checksum_matches' => $row->source && hash_equals((string) $row->source->checksum_sha256, (string) $row->source_checksum),
                    ])->all(),
                    'context_subject_node_id' => (string) data_get($resolverContext, 'subject_node.id'),
                    'context_phase_code' => (string) data_get($resolverContext, 'phase.code'),
                    'context_version_id' => (string) data_get($resolverContext, 'curriculum_version_id'),
                    'context_owner_id' => (string) data_get($resolverContext, 'curriculum_owner_id'),
                ],
                'assignment' => [
                    'id' => (string) $fixture['assignment']->id,
                    'tenant_id' => (string) $fixture['assignment']->tenant_id,
                    'registration_id' => (string) $fixture['assignment']->tenant_curriculum_registration_id,
                    'version_id' => (string) $fixture['assignment']->multi_curriculum_version_id,
                    'owner_id' => (string) $fixture['assignment']->curriculum_owner_id,
                    'snapshot' => $fixture['assignment']->curriculum_context_snapshot,
                ],
                'registration' => [
                    'id' => (string) $mapping['registration']->id,
                    'tenant_id' => (string) $mapping['registration']->tenant_id,
                    'version_id' => (string) $mapping['registration']->multi_curriculum_version_id,
                    'owner_id' => (string) $mapping['registration']->curriculum_owner_id,
                    'status' => $mapping['registration']->status,
                ],
                'subject_structure' => $subjectRecord ? [
                    'id' => (string) $subjectRecord->id,
                    'tenant_id' => (string) $subjectRecord->tenant_id,
                    'version_id' => (string) $subjectRecord->multi_curriculum_version_id,
                    'parent_phase_id' => (string) $subjectRecord->parent_id,
                    'node_type' => $subjectRecord->node_type,
                    'status' => $subjectRecord->status,
                    'is_official' => (bool) $subjectRecord->is_official,
                    'is_editable' => (bool) $subjectRecord->is_editable,
                ] : null,
                'parent_phase' => $parentPhaseRecord ? [
                    'id' => (string) $parentPhaseRecord->id,
                    'tenant_id' => (string) $parentPhaseRecord->tenant_id,
                    'version_id' => (string) $parentPhaseRecord->multi_curriculum_version_id,
                    'code' => $parentPhaseRecord->code,
                    'node_type' => $parentPhaseRecord->node_type,
                    'status' => $parentPhaseRecord->status,
                    'is_official' => (bool) $parentPhaseRecord->is_official,
                ] : null,
                'expected_cp' => $cpRecord ? [
                    'id' => (string) $cpRecord->id,
                    'tenant_id' => (string) $cpRecord->tenant_id,
                    'version_id' => (string) $cpRecord->multi_curriculum_version_id,
                    'subject_structure_id' => (string) $cpRecord->multi_curriculum_structure_id,
                    'status' => $cpRecord->status,
                    'outcome_type' => $cpRecord->outcome_type,
                    'is_official' => (bool) $cpRecord->is_official,
                    'is_editable' => (bool) $cpRecord->is_editable,
                    'source_id' => (string) $cpRecord->source_id,
                    'source_checksum' => (string) $cpRecord->source_checksum,
                    'source' => $cpRecord->source ? [
                        'tenant_id' => (string) $cpRecord->source->tenant_id,
                        'verification_status' => $cpRecord->source->verification_status,
                        'checksum_sha256' => (string) $cpRecord->source->checksum_sha256,
                    ] : null,
                ] : null,
                'resolved_cp_ids' => collect($options['cp_options'])->pluck('id')->all(),
            ];
            $this->assertContains(
                (string) $mapping['cp']->id,
                collect($options['cp_options'])->pluck('id')->all(),
                'CP must resolve for FASE_' . $phaseCode . '; diagnostic=' . json_encode($diagnostic, JSON_UNESCAPED_SLASHES)
            );
            $this->assertContains((string) $mapping['tp']->id, collect($options['outcome_options'])->pluck('id')->all(), 'TP must resolve for FASE_' . $phaseCode);
            $this->assertContains((string) $mapping['atp']->id, collect($options['outcome_options'])->pluck('id')->all(), 'ATP must resolve for FASE_' . $phaseCode);

            $component = new QuestionDocxImport();
            $component->selectedAssignmentId = (string) $fixture['assignment']->id;
            (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
                'source_number' => 1,
                'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
                'mapping_manual' => false,
            ]]);
            (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);
            $this->assertSame((string) $mapping['cp']->id, $component->mappingCpSelections[0], 'Preview CP must auto-fill for FASE_' . $phaseCode);
            $this->assertNotEmpty($component->mappingOutcomeSelections[0], 'Preview TP/ATP must auto-fill for FASE_' . $phaseCode);

            $resolved = $resolver->resolveValidated(
                $fixture['assignment'],
                'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.'
            );
            $this->assertSame([(string) $mapping['cp']->id], $resolved['cp_ids']);
            $this->assertNotEmpty($resolved['outcome_ids']);

            $result = $this->importDocxRows($fixture, [
                $this->docxDraftRow([
                    'cp_ids' => [(string) $mapping['cp']->id],
                    'outcome_ids' => [(string) $mapping['tp']->id],
                ]),
            ], 'registered-phase-' . $phaseCode);
            $version = $this->draftVersionFromImport($result);

            $this->assertSame(0, $result['pending_mapping_count']);
            $this->assertSame('MAPPED', data_get($version->metadata, 'curriculum_mapping.status'));
            $this->assertDatabaseHas('question_version_curriculum_mappings', [
                'question_version_id' => $version->id,
                'multi_learning_outcome_id' => $mapping['cp']->id,
                'tenant_curriculum_registration_id' => $mapping['registration']->id,
            ]);
            $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
                'question_version_id' => $version->id,
                'tenant_learning_outcome_id' => $mapping['tp']->id,
                'tenant_curriculum_registration_id' => $mapping['registration']->id,
            ]);
        }
    }

    public function test_docx_preview_keeps_manual_choices_when_validated_cp_match_is_ambiguous(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $mapping['cp']->update(['description' => 'Ibadah fikih bersuci wudhu']);
        $mapping['tp']->update(['title' => 'Ibadah fikih bersuci wudhu']);
        $mapping['atp']->update(['title' => 'Ibadah fikih bersuci wudhu']);
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 15,
            'stem' => 'Jelaskan tata cara bersuci dan wudhu dalam ibadah.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $questions = (new \ReflectionProperty($component, 'questions'))->getValue($component);
        $this->assertSame([(string) $mapping['cp']->id], $questions[0]['mapping_cp_ids']);
        $this->assertSame([], $questions[0]['mapping_outcome_ids']);
        $this->assertSame('', $component->mappingOutcomeSelections[0]);
        $this->assertSame('PENDING_TEACHER', $questions[0]['mapping_status']);
    }

    public function test_docx_preview_rejects_invalid_mapping_without_mutating_preview_batch(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 15,
            'stem' => 'Soal ibadah dan fikih.',
            'mapping_cp_ids' => [],
            'mapping_outcome_ids' => [],
            'mapping_manual' => false,
        ]]);

        try {
            $component->updateQuestionMapping(0, 'cp', [(string) \Illuminate\Support\Str::uuid()]);
            $this->fail('Mapping di luar pilihan registry tervalidasi harus ditolak.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('curriculumMapping', $exception->errors());
        }

        $questions = (new \ReflectionProperty($component, 'questions'))->getValue($component);
        $this->assertSame([], $questions[0]['mapping_cp_ids']);
        $this->assertSame([], $questions[0]['mapping_outcome_ids']);
        $this->assertFalse($questions[0]['mapping_manual']);
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, Question::query()->count());
        $this->assertNotEmpty($mapping['cp']->id);
    }

    public function test_docx_bulk_save_keeps_publish_and_draft_questions_in_one_batch(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $publishRow = $this->docxDraftRow();
        $draftRow = $this->docxDraftRow();
        $draftRow['source_number'] = 2;
        $draftRow['source_locator']['sequence'] = 2;
        $draftRow['default_points'] = 50;

        // Both rows are structurally valid. The teacher explicitly publishes
        // the first and keeps the second as DRAFT; neither row may be lost
        // because the batch contains mixed dispositions.
        $result = $this->importDocxRows(
            $fixture,
            [$publishRow, $draftRow],
            'bulk-save-publish-and-draft',
            [1]
        );

        $this->assertSame(2, $result['imported']);
        $this->assertSame(2, $result['question_count']);
        $this->assertSame(1, $result['published']);
        $this->assertSame(1, $result['draft']);
        $this->assertSame(0, $result['needs_repair']);
        $this->assertCount(2, $result['question_ids']);
        $this->assertSame(2, DB::table('question_docx_import_items')->count());
        $this->assertSame(1, QuestionVersion::query()
            ->whereIn('question_id', $result['question_ids'])
            ->where('status', 'PUBLISHED')
            ->count());
        $this->assertSame(1, QuestionVersion::query()
            ->whereIn('question_id', $result['question_ids'])
            ->where('status', 'DRAFT')
            ->count());
    }

    public function test_docx_import_persists_valid_cp_tp_and_atp_mapping_relations(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [$mapping['cp']->id],
                'outcome_ids' => [$mapping['tp']->id, $mapping['atp']->id],
            ]),
        ], 'valid-cp-tp-atp');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('MAPPED', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $version->id,
            'multi_learning_outcome_id' => $mapping['cp']->id,
            'mapping_role' => 'CP',
            'tenant_curriculum_registration_id' => $mapping['registration']->id,
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $version->id,
            'tenant_learning_outcome_id' => $mapping['tp']->id,
            'mapping_role' => 'TP',
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $version->id,
            'tenant_learning_outcome_id' => $mapping['atp']->id,
            'mapping_role' => 'ATP',
        ]);
        $this->assertSame(3, DB::table('question_version_structure_mappings')
            ->where('question_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->where('id', data_get($version->metadata, 'docx_import.batch_id'))->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    public function test_docx_import_with_registration_version_mismatch_is_pending_and_keeps_batch_ledger(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture, false);
        // MySQL's assignment/registration composite FK correctly forbids a
        // cross-tenant registration. Exercise the same unsafe mismatch with a
        // different version owned by the same tenant, which the FK permits.
        $otherTenant = $fixture['tenant'];
        $foreignCurriculum = MultiCurriculum::create([
            'tenant_id' => $otherTenant->id,
            'code' => 'DOCX-OTHER-' . strtoupper(substr((string) $otherTenant->id, 0, 8)),
            'name' => 'Other version synthetic curriculum',
            'status' => 'ACTIVE',
        ]);
        $foreignVersion = MultiCurriculumVersion::create([
            'tenant_id' => $otherTenant->id,
            'multi_curriculum_id' => $foreignCurriculum->id,
            'version_code' => 'DOCX-FOREIGN-1',
            'title' => 'Other version synthetic curriculum',
            'effective_year' => 2026,
            'status' => 'ACTIVE',
            'is_official' => true,
            'is_editable' => false,
        ]);
        $foreignRegistration = TenantCurriculumRegistration::create([
            'tenant_id' => $otherTenant->id,
            'multi_curriculum_version_id' => $foreignVersion->id,
            'curriculum_owner_id' => $otherTenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $fixture['assignment']->forceFill([
            'tenant_curriculum_registration_id' => $foreignRegistration->id,
        ])->save();
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [$mapping['cp']->id],
                // Registration validation runs before any outcome lookup; a UUID
                // sentinel avoids creating assignment-bound children whose FK
                // correctly prevents changing the assignment's registration.
                'outcome_ids' => [(string) \Illuminate\Support\Str::uuid()],
            ]),
        ], 'registration-version-mismatch');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertStringContainsString('Registrasi kurikulum', (string) data_get($version->metadata, 'curriculum_mapping.message'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    public function test_docx_import_rejects_outcome_with_unselected_parent_cp_without_losing_batch(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [$mapping['otherCp']->id],
                'outcome_ids' => [$mapping['tp']->id],
            ]),
        ], 'wrong-parent-cp');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertStringContainsString('terhubung', (string) data_get($version->metadata, 'curriculum_mapping.message'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    public function test_docx_import_without_curriculum_manage_keeps_valid_pair_pending_without_mapping_writes(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $permission = Permission::query()->where('name', 'curriculum.manage')->firstOrFail();
        $fixture['role']->permissions()->detach($permission->id);
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [$mapping['cp']->id],
                'outcome_ids' => [$mapping['tp']->id],
            ]),
        ], 'without-curriculum-manage');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertStringContainsString('curriculum.manage', (string) data_get($version->metadata, 'curriculum_mapping.message'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    private function createDocxMediaFixtureArchive(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'niskala-docx-media-');
        if ($path === false) {
            throw new \RuntimeException('Unable to allocate temporary DOCX fixture.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new \RuntimeException('Unable to create temporary DOCX fixture archive.');
        }

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=',
            true
        );
        if (!is_string($png)) {
            $zip->close();
            @unlink($path);
            throw new \RuntimeException('Unable to decode test PNG fixture.');
        }

        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<w:body><w:p><w:r><w:drawing><a:blip r:embed="rIdDocxImage1"/>'
            . '</w:drawing></w:r></w:p></w:body></w:document>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdDocxImage1"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            . ' Target="media/image1.png"/>'
            . '</Relationships>');
        $zip->addFromString('word/media/image1.png', $png);
        $zip->close();

        return $path;
    }

    public function test_docx_import_db_failure_rolls_back_batch_ledger_question_relations_and_media_files(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        Storage::fake('local');

        $filePath = $this->createDocxMediaFixtureArchive();

        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$armed): void {
            $sql = strtolower(ltrim($query->sql));
            if ($armed && str_starts_with($sql, 'insert') && str_contains($sql, 'question_docx_import_batches')) {
                $armed = false;
                throw new \RuntimeException('Injected DOCX batch ledger insert failure after media attachment.');
            }
        });

        try {
            app(DocxQuestionDraftImporter::class)->import(
                [$this->docxDraftRow([], true)],
                hash('sha256', 'docx-media-db-rollback-' . (string) \Illuminate\Support\Str::uuid()),
                (string) $fixture['assignment']->id,
                [],
                [],
                null,
                null,
                $filePath,
                [],
                false
            );
            $this->fail('Injected DB failure must escape and roll back the complete DOCX transaction.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Injected DOCX batch ledger insert failure', $exception->getMessage());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_options')->count());
        $this->assertSame(0, DB::table('media_assets')->count());
        $this->assertSame(0, DB::table('question_version_media')->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->whereIn('action', ['QUESTION_DOCX_MEDIA_ATTACHED', 'QUESTION_IMPORTED_FROM_DOCX'])->count());
        $this->assertSame([], Storage::disk('local')->allFiles('private/tenants/' . $fixture['tenant']->id . '/media'));
        @unlink($filePath);
    }

}
