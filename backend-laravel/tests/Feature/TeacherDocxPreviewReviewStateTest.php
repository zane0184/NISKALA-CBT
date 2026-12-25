<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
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
use App\Models\TenantCurriculumSubjectMapping;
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
use Illuminate\Database\QueryException;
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
        $cachedQuestions[0]['mapping_cp_ids'] = [];
        $cachedQuestions[0]['mapping_outcome_ids'] = [];
        $cachedQuestions[0]['mapping_manual'] = true;
        \Illuminate\Support\Facades\Cache::put($cacheKey, $cachedQuestions, now()->addMinutes(60));

        $component
            ->call('updateQuestionField', 0, 'publish_on_import', false)
            ->assertHasNoErrors()
            ->call('updateQuestionField', 1, 'publish_on_import', false)
            ->assertHasNoErrors()
            ->call('importQuestions')
            ->assertHasNoErrors()
            ->assertStatus(200)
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
        $this->assertSame(['DRAFT', 'DRAFT'], $questions->pluck('status')->sort()->values()->all());
        $this->assertSame(['DRAFT', 'DRAFT'], $versions->pluck('status')->sort()->values()->all());
        $mappingStates = $versions->map(fn (QuestionVersion $version): string =>
            (string) data_get($version->metadata, 'curriculum_mapping.status')
        )->sort()->values()->all();
        $this->assertSame(['PENDING_TEACHER', 'PENDING_TEACHER'], $mappingStates);
        $pendingVersion = $versionBySourceNumber->get(1);
        $this->assertSame('PENDING_TEACHER', data_get($pendingVersion->metadata, 'curriculum_mapping.status'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $pendingVersion->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $pendingVersion->id)->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')->where('question_version_id', $pendingVersion->id)->count());
        $this->assertStringContainsString('Kandidat CP atau TP/ATP tidak tersedia secara unik', (string) data_get($pendingVersion->metadata, 'curriculum_mapping.message'));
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
        $this->assertSame(['DRAFT_BY_CHOICE', 'DRAFT_BY_CHOICE'], $items->pluck('state')->all());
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
                throw new QueryException(
                    'mysql',
                    $query->sql,
                    $query->bindings,
                    new \PDOException('Injected SQL failure after import rows, at batch insert.')
                );
            }
        });

        Livewire::test(QuestionDocxImport::class)
            ->set('file', $file)
            ->call('preview')
            ->assertHasNoErrors()
            ->call('updateQuestionField', 0, 'publish_on_import', false)
            ->assertHasNoErrors()
            ->call('importQuestions')
            ->assertHasErrors('docx')
            ->assertSee('Penyimpanan batch soal gagal karena kendala database');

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
        $this->assertStringNotContainsString('resolveValidated(', $componentSource);
        $this->assertStringContainsString("hasPermission('curriculum.manage')", $serviceSource);
        $this->assertStringContainsString('throw new AuthorizationException(', $serviceSource);
        $this->assertStringContainsString('catch (AuthorizationException $exception)', $importerSource);
        $this->assertStringContainsString("'status' => \$mappingStatus", $importerSource);
    }



    public function test_docx_import_persists_local_draft_cp_tp_and_atp_without_source_checksum(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture, true);

        $mapping['cp']->forceFill([
            'status' => 'DRAFT',
            'source_id' => null,
            'source_checksum' => null,
            'is_official' => false,
            'is_editable' => true,
        ])->save();
        foreach ([$mapping['tp'], $mapping['atp']] as $outcome) {
            $outcome->forceFill([
                'status' => 'DRAFT',
                'is_current' => false,
            ])->save();
        }

        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
        $official = $resolver->validatedOptionsForAssignment($fixture['assignment']->fresh());
        $local = $resolver->draftOptionsForAssignment($fixture['assignment']->fresh());

        $this->assertNotContains(
            (string) $mapping['cp']->id,
            array_column($official['cp_options'], 'id'),
            'A local draft CP without checksum must not be promoted into the verified options.'
        );
        $this->assertSame([], $official['outcome_options']);
        $this->assertSame([(string) $mapping['cp']->id], array_column($local['cp_draft_options'], 'id'));
        $this->assertEqualsCanonicalizing(
            [(string) $mapping['tp']->id, (string) $mapping['atp']->id],
            array_column($local['outcome_draft_options'], 'id')
        );

        $this->actingAs($fixture['user']);
        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [(string) $mapping['cp']->id],
                'outcome_ids' => [(string) $mapping['tp']->id, (string) $mapping['atp']->id],
            ]),
        ], 'persist-local-draft-cp-tp-atp');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('MAPPED', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertSame(
            [(string) $mapping['cp']->id],
            DB::table('question_version_curriculum_mappings')
                ->where('question_version_id', $version->id)
                ->pluck('multi_learning_outcome_id')->map('strval')->all()
        );
        $this->assertEqualsCanonicalizing(
            [(string) $mapping['tp']->id, (string) $mapping['atp']->id],
            DB::table('question_version_tenant_outcome_mappings')
                ->where('question_version_id', $version->id)
                ->pluck('tenant_learning_outcome_id')->map('strval')->all()
        );
        $this->assertGreaterThan(
            0,
            DB::table('question_version_structure_mappings')
                ->where('question_version_id', $version->id)->count()
        );
    }

    public function test_curriculum_mapping_rejects_cross_tenant_subject_and_phase_outcomes(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture, true);
        $this->actingAs($fixture['user']);

        $version = $this->draftVersionFromImport($this->importDocxRows(
            $fixture,
            [$this->docxDraftRow()],
            'scope-rejection-base-version'
        ));

        $otherFixture = $this->createGuruAssignment();
        $otherMapping = $this->seedDocxCurriculumMapping($otherFixture, true);

        // createGuruAssignment() installs its tenant in the application context.
        // Restore the primary fixture before asserting resolver isolation and
        // creating deliberately cross-subject outcomes; otherwise model tenant
        // scopes and composite registration FKs observe the secondary tenant.
        $primaryTenantContext = new TenantContext();
        $primaryTenantContext->setTenantId($fixture['tenant']->id);
        $this->app->instance(TenantContext::class, $primaryTenantContext);

        $makeScopedOutcome = function (string $code, array $overrides = []) use ($fixture, $mapping): TenantLearningOutcome {
            return TenantLearningOutcome::create(array_merge([
                'tenant_id' => $fixture['tenant']->id,
                'tenant_curriculum_registration_id' => $mapping['registration']->id,
                'multi_curriculum_version_id' => $mapping['version']->id,
                'curriculum_owner_id' => $mapping['registration']->curriculum_owner_id,
                'subject_id' => $fixture['subject']->id,
                'multi_curriculum_structure_id' => $mapping['subjectNode']->id,
                'teacher_subject_assignment_id' => $fixture['assignment']->id,
                'academic_year_id' => $fixture['assignment']->academic_year_id,
                'semester_id' => $fixture['assignment']->semester_id,
                'parent_cp_id' => $mapping['cp']->id,
                'parent_tp_id' => null,
                'outcome_type' => 'TP',
                'code' => $code,
                'title' => $code,
                'description' => $code,
                'sequence_number' => 99,
                'is_current' => false,
                'status' => 'DRAFT',
                'author_user_id' => $fixture['user']->id,
                'metadata' => ['grade_level' => '4', 'phase_code' => 'B'],
            ], $overrides));
        };

        $crossTenant = $otherMapping['tp'];
        // A cross-subject outcome must still satisfy the tenant/subject
        // composite FK; use a second subject owned by the primary tenant.
        $otherSubject = Subject::factory()->create(['name' => 'IPAS Cross Scope', 'code' => 'IPAS-CS']);
        $crossSubject = $makeScopedOutcome('TP-CROSS-SUBJECT', [
            'subject_id' => $otherSubject->id,
        ]);
        $crossPhase = $makeScopedOutcome('TP-CROSS-PHASE', [
            'metadata' => ['grade_level' => '4', 'phase_code' => 'C'],
        ]);

        foreach ([
            'cross-tenant' => $crossTenant->id,
            'cross-subject' => $crossSubject->id,
            'cross-phase' => $crossPhase->id,
        ] as $scope => $outcomeId) {
            try {
                app(\App\Services\TeacherPortal\QuestionVersionCurriculumMappingService::class)
                    ->sync($version, (string) $fixture['assignment']->id, [(string) $mapping['cp']->id], [(string) $outcomeId]);
                $this->fail("Mapping {$scope} outcome must be rejected.");
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertArrayHasKey('selectedOutcomeIds', $exception->errors(), "{$scope} rejection must fail closed.");
            }
        }

        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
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
            'document_number' => 'DOCX-' . strtoupper(substr(hash('sha256', (string) $fixture['subject']->id), 0, 24)),
            'title' => 'Synthetic curriculum fixture; not government provenance',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:docx-mapping:' . (string) $fixture['subject']->id,
            'checksum_sha256' => $checksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);

        // The package guard accepts only the registered Kurmer package identity.
        // Reuse that tenant-local curriculum across subject fixtures; each subject
        // gets its own version so the test remains isolated without weakening guards.
        $curriculum = MultiCurriculum::firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'KURIKULUM_MERDEKA'],
            ['name' => 'Kurikulum Merdeka (test fixture)', 'status' => 'ACTIVE']
        );
        $subjectFixtureKey = strtoupper(substr(hash('sha256', (string) $fixture['subject']->id), 0, 16));
        $version = MultiCurriculumVersion::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'DOCX-TEST-' . $subjectFixtureKey,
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
            'code' => strtoupper((string) $fixture['subject']->code),
            'title' => 'Matematika (fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $frameworkCodes = [
            'PANCA_CINTA' => ['CINTA_ALLAH_RASUL', 'CINTA_ILMU', 'CINTA_LINGKUNGAN', 'CINTA_DIRI_SESAMA', 'CINTA_TANAH_AIR'],
            'PM_PRINCIPLE' => ['MEMULIAKAN', 'BERKESADARAN', 'BERMAKNA', 'MENGGEMBIRAKAN'],
            'PM_OLAH' => ['OLAH_PIKIR', 'OLAH_HATI', 'OLAH_RASA', 'OLAH_RAGA'],
            'PM_FRAMEWORK' => ['PRAKTIK_PEDAGOGIS', 'LINGKUNGAN_PEMBELAJARAN', 'KEMITRAAN_PEMBELAJARAN', 'PEMANFAATAN_DIGITAL'],
            'DIMENSI_PROFIL_LULUSAN' => ['KEIMANAN_KETAKWAAN', 'KEWARGAAN', 'PENALARAN_KRITIS', 'KREATIVITAS', 'KOLABORASI', 'KEMANDIRIAN', 'KESEHATAN', 'KOMUNIKASI'],
        ];
        $frameworkNodes = [];
        foreach ($frameworkCodes as $role => $codes) {
            foreach ($codes as $code) {
                $frameworkNodes[$role][] = MultiCurriculumStructure::create([
                    'tenant_id' => $tenant->id,
                    'multi_curriculum_version_id' => $version->id,
                    'parent_id' => $phase->id,
                    'node_type' => $role,
                    'code' => $code,
                    'title' => 'Test fixture ' . $code,
                    'status' => 'ACTIVE',
                    'source_id' => $source->id,
                    'is_official' => true,
                    'is_editable' => false,
                ]);
            }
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

        $makeCp = function (string $code) use ($tenant, $version, $subjectNode, $source, $checksum, $fixtureGradeLevel, $phaseCode): MultiLearningOutcome {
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
                'metadata' => [
                    'grade_level' => (string) $fixtureGradeLevel,
                    'phase_code' => strtoupper($phaseCode),
                    'fixture_only' => true,
                    'not_government_artifact' => true,
                ],
            ]);
        };
        $cp = $makeCp('CP-DOCX-VALID');
        $otherCp = $makeCp('CP-DOCX-OTHER');

        $makeOutcome = function (
            string $type,
            string $code,
            string $parentCpId,
            ?string $parentTpId = null
) use ($tenant, $user, $assignment, $registration, $version, $subjectNode, $frameworkNodes, $deferredAssignment, $fixtureGradeLevel, $phaseCode): TenantLearningOutcome {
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
                'metadata' => [
                    'grade_level' => (string) $fixtureGradeLevel,
                    'phase_code' => strtoupper($phaseCode),
                    'fixture_only' => true,
                    'not_government_artifact' => true,
                ],
            ]);

            // The canonical structure-mapping table requires a non-null
            // registration tuple matching teacher_subject_assignments. A
            // DEFERRED assignment has NULL registration/version/owner columns,
            // so it cannot legally own these mapping rows under the existing FK.
            // Keep this fixture honest: do not bypass or weaken that constraint.
            if (!$deferredAssignment) {
                foreach ($frameworkNodes as $role => $nodes) {
                    foreach ($nodes as $node) {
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

    public function test_docx_preview_fails_closed_for_unverified_curriculum_package(): void
    {
        $fixture = $this->createGuruAssignment();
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
        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame([], $questions[0]['mapping_cp_ids']);
        $this->assertSame([], $questions[0]['mapping_outcome_ids']);
        $this->assertSame('PENDING_TEACHER', $questions[0]['mapping_status']);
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
        $component->batchToken = (string) \Illuminate\Support\Str::random(64);
        $cacheKey = 'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $component->batchToken;
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $component->mappingCpSelections = [0 => (string) \Illuminate\Support\Str::uuid()];
        $component->mappingOutcomeSelections = [0 => (string) \Illuminate\Support\Str::uuid()];
        $component->curriculumCpOptions = [['id' => (string) \Illuminate\Support\Str::uuid(), 'label' => 'CP stale']];
        $component->curriculumOutcomeOptions = [[
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'parent_cp_id' => (string) \Illuminate\Support\Str::uuid(),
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

    public function test_docx_preview_hydrate_does_not_restore_unverified_mapping_choices(): void
    {
        $fixture = $this->createGuruAssignment();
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
            'mapping_cp_ids' => [],
            'mapping_outcome_ids' => [],
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);

        $questionProperty = new \ReflectionProperty($component, 'questions');
        $restoredQuestions = $questionProperty->getValue($component);
        $invalidCpId = (string) \Illuminate\Support\Str::uuid();
        $restoredQuestions[0]['mapping_manual'] = true;
        $restoredQuestions[0]['mapping_cp_ids'] = [$invalidCpId];
        $restoredQuestions[0]['mapping_outcome_ids'] = [];
        $questionProperty->setValue($component, $restoredQuestions);
        \Illuminate\Support\Facades\Cache::put(
            'teacher-docx-import:' . (string) $fixture['user']->id . ':' . $component->batchToken,
            $restoredQuestions,
            now()->addMinutes(60)
        );

        $component->mappingCpSelections = [];
        $component->mappingOutcomeSelections = [];
        $component->hydrate();

        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame('', $component->mappingCpSelections[0]);
        $this->assertSame('', $component->mappingOutcomeSelections[0]);
        $this->assertSame([$invalidCpId], $questionProperty->getValue($component)[0]['mapping_cp_ids']);
        $this->assertSame([], $questionProperty->getValue($component)[0]['mapping_outcome_ids']);
    }


    public function test_multi_subject_dropdowns_keep_verified_cp_and_show_assigned_teacher_tp_atp_with_status(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $firstMapping = $this->seedDocxCurriculumMapping($fixture, true);

        // Add a second subject/assignment under the same standalone school.
        $secondSubject = Subject::factory()->create(['name' => 'IPAS', 'code' => 'IPAS']);
        $secondAssignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $fixture['assignment']->teacher_profile_id,
            'subject_id' => $secondSubject->id,
            'rombel_id' => $fixture['assignment']->rombel_id,
            'academic_year_id' => $fixture['assignment']->academic_year_id,
            'semester_id' => $fixture['assignment']->semester_id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $fixture['user']->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);
        $secondFixture = $fixture;
        $secondFixture['subject'] = $secondSubject;
        $secondFixture['assignment'] = $secondAssignment;
        $secondMapping = $this->seedDocxCurriculumMapping($secondFixture, true);

        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
        foreach ([
            [$fixture['assignment'], $firstMapping],
            [$secondAssignment, $secondMapping],
        ] as [$assignment, $mapping]) {
            $options = $resolver->validatedOptionsForAssignment($assignment);

            $this->assertContains(
                (string) $mapping['cp']->id,
                array_column($options['cp_options'], 'id'),
                'Verified official CP must remain visible independently of TP/ATP projections.'
            );
            $this->assertContains((string) $mapping['tp']->id, array_column($options['outcome_options'], 'id'));
            $this->assertContains((string) $mapping['atp']->id, array_column($options['outcome_options'], 'id'));

            $teacherOptions = collect($options['outcome_options'])->where('origin', 'TEACHER_AUTHORED');
            $this->assertCount(2, $teacherOptions);
            $this->assertTrue($teacherOptions->every(
                fn (array $option): bool => $option['status'] === 'PUBLISHED'
                    && str_contains($option['label'], 'TP/ATP guru')
                    && str_contains($option['label'], 'PUBLISHED')
            ));
        }

        // DOCX preview consumes the same resolver projection for the selected
        // assignment; it must expose both dropdowns without a compatibility
        // fallback or synthetic curriculum data.
        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $secondAssignment->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 1,
            'stem' => 'Materi CP-DOCX-VALID untuk mapel IPAS.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $this->assertNotEmpty($component->curriculumCpOptions);
        $this->assertNotEmpty($component->curriculumOutcomeOptions);
        $this->assertSame('PENDING_TEACHER', (
            new \ReflectionProperty($component, 'questions')
        )->getValue($component)[0]['mapping_status']);
    }


    public function test_unverified_registry_exposes_no_assignment_bound_tp_atp_options(): void
    {
        $fixture = $this->createGuruAssignment();

        $options = app(\App\Services\Questions\CurriculumAutoMappingResolver::class)
            ->validatedOptionsForAssignment($fixture['assignment']);

        $this->assertSame([], $options['cp_options']);
        $this->assertSame([], $options['outcome_options']);
    }


    public function test_assignment_without_supported_registration_cannot_recover_curriculum_context(): void
    {
        $fixture = $this->createGuruAssignment();
        $contextService = app(\App\Services\TeacherPortal\TeacherCurriculumContextService::class);
        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);

        $context = $contextService->forAssignment($fixture['assignment']);
        $this->assertEmpty($context['registration_id'] ?? null);
        $this->assertSame('__NO_SUPPORTED_ACTIVE_CURRICULUM__', $context['curriculum_version_id']);

        $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
        $this->assertSame([], $options['cp_options']);
        $this->assertSame([], $options['outcome_options']);
        $this->assertSame(0, TenantCurriculumRegistration::query()
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('status', 'ACTIVE')
            ->count());
    }


    public function test_verified_cp_remains_visible_when_assignment_has_no_tp_atp_outcomes(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture, false);
        $this->actingAs($fixture['user']);

        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
        $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
        $this->assertContains((string) $mapping['cp']->id, array_column($options['cp_options'], 'id'));
        $this->assertSame([], $options['outcome_options']);

        $component = new QuestionDocxImport();
        $component->selectedAssignmentId = (string) $fixture['assignment']->id;
        (new \ReflectionProperty($component, 'questions'))->setValue($component, [[
            'source_number' => 1,
            'stem' => 'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.',
            'mapping_manual' => false,
        ]]);
        (new \ReflectionMethod($component, 'reapplyCurriculumDefaults'))->invoke($component);

        $this->assertNotEmpty($component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame('', $component->mappingCpSelections[0]);
        $this->assertSame('', $component->mappingOutcomeSelections[0]);
        $question = (new \ReflectionProperty($component, 'questions'))->getValue($component);
        $this->assertSame('PENDING_TEACHER', $question[0]['mapping_status']);
    }

    public function test_resolver_recovers_stale_subject_snapshot_and_nested_grade_phase_hierarchy(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $assignment = $fixture['assignment'];
        $snapshot = (array) $assignment->curriculum_context_snapshot;
        $snapshot['subject']['official_structure_id'] = '00000000-0000-4000-8000-000000000000';
        $assignment->forceFill(['curriculum_context_snapshot' => $snapshot])->save();

        $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);
        $staleSnapshotOptions = $resolver->validatedOptionsForAssignment($assignment->fresh());
        $this->assertContains(
            (string) $mapping['cp']->id,
            array_column($staleSnapshotOptions['cp_options'], 'id'),
            'A stale snapshot subject ID must not hide the subject node resolved from the current registry.'
        );

        $phase = MultiCurriculumStructure::query()
            ->whereKey($mapping['subjectNode']->parent_id)
            ->firstOrFail();
        $gradeNode = MultiCurriculumStructure::create([
            'tenant_id' => $fixture['tenant']->id,
            'multi_curriculum_version_id' => $mapping['version']->id,
            'parent_id' => $phase->id,
            'node_type' => 'GRADE_LEVEL',
            'code' => 'MI_4',
            'title' => 'Kelas IV (fixture)',
            'status' => 'ACTIVE',
            'source_id' => $mapping['source']->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $mapping['subjectNode']->forceFill(['parent_id' => $gradeNode->id])->save();
        TenantCurriculumSubjectMapping::create([
            'tenant_id' => $fixture['tenant']->id,
            'subject_id' => $fixture['subject']->id,
            'tenant_curriculum_registration_id' => $mapping['registration']->id,
            'multi_curriculum_version_id' => $mapping['version']->id,
            'curriculum_owner_id' => $mapping['registration']->curriculum_owner_id,
            'multi_curriculum_structure_id' => $mapping['subjectNode']->id,
            'status' => 'ACTIVE',
            'created_by' => $fixture['user']->id,
        ]);

        // Keep stale subject, phase, and grade snapshot values in place:
        // the resolver must use the active subject mapping and live assignment
        // phase/grade while walking the official phase ancestry.
        $snapshot['phase']['code'] = 'C';
        $snapshot['grade']['level'] = 6;
        $assignment->forceFill(['curriculum_context_snapshot' => $snapshot])->save();
        $nestedHierarchyOptions = $resolver->validatedOptionsForAssignment($assignment->fresh());
        $this->assertContains(
            (string) $mapping['cp']->id,
            array_column($nestedHierarchyOptions['cp_options'], 'id'),
            'An official subject nested below GRADE_LEVEL must still resolve through its official PHASE ancestor.'
        );
        $this->assertContains((string) $mapping['tp']->id, array_column($nestedHierarchyOptions['outcome_options'], 'id'));
    }

    public function test_livewire_docx_parse_preview_keeps_unverified_curriculum_dropdowns_empty(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $file = UploadedFile::fake()->createWithContent(
            'preview-unverified-package.docx',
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

        Livewire::test(QuestionDocxImport::class)
            ->set('selectedAssignmentId', (string) $fixture['assignment']->id)
            ->set('file', $file)
            ->call('preview')
            ->assertSet('hasPreview', true)
            ->assertSet('curriculumCpOptions', [])
            ->assertSet('curriculumOutcomeOptions', [])
            ->assertSet('mappingCpSelections.0', '')
            ->assertSet('mappingOutcomeSelections.0', '');
    }


    public function test_docx_auto_mapping_fails_closed_for_unregistered_assignments_across_all_phases(): void
    {
        foreach (['A' => 2, 'B' => 4, 'C' => 5] as $phaseCode => $gradeLevel) {
            $fixture = $this->createGuruAssignment();
            $fixture['phase']->update(['code' => 'FASE_' . $phaseCode]);
            $fixture['grade']->update(['level' => $gradeLevel]);
            $fixture['assignment']->update([
                'curriculum_context_snapshot' => [
                    'phase' => ['code' => $phaseCode],
                    'grade' => ['level' => $gradeLevel],
                ],
            ]);

            $tenantContext = new TenantContext();
            $tenantContext->setTenantId((string) $fixture['tenant']->id);
            $this->app->instance(TenantContext::class, $tenantContext);
            $resolver = app(\App\Services\Questions\CurriculumAutoMappingResolver::class);

            $options = $resolver->validatedOptionsForAssignment($fixture['assignment']);
            $resolved = $resolver->resolveValidated(
                $fixture['assignment'],
                'Jelaskan tata cara bersuci dan wudhu sebelum melaksanakan ibadah shalat.'
            );

            $this->assertSame([], $options['cp_options'], 'CP options must stay empty for FASE_' . $phaseCode);
            $this->assertSame([], $options['outcome_options'], 'TP/ATP options must stay empty for FASE_' . $phaseCode);
            $this->assertSame([], $resolved['cp_ids']);
            $this->assertSame([], $resolved['outcome_ids']);
        }
    }


    public function test_docx_preview_does_not_auto_map_unverified_package_when_text_matches(): void
    {
        $fixture = $this->createGuruAssignment();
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
        $this->assertSame([], $component->curriculumCpOptions);
        $this->assertSame([], $component->curriculumOutcomeOptions);
        $this->assertSame([], $questions[0]['mapping_cp_ids']);
        $this->assertSame([], $questions[0]['mapping_outcome_ids']);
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

    public function test_docx_bulk_save_keeps_35_questions_and_mixed_publish_draft_statuses(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $rows = [];
        for ($sequence = 1; $sequence <= 35; $sequence++) {
            $row = $this->docxDraftRow([
                'cp_ids' => [$mapping['cp']->id],
                'outcome_ids' => [$mapping['tp']->id, $mapping['atp']->id],
            ]);
            $row['source_number'] = $sequence;
            $row['source_locator']['sequence'] = $sequence;
            $row['stem'] = 'Soal batch ' . $sequence . ': berapakah hasil dua ditambah dua?';
            $rows[] = $row;
        }

        // Keep the first question PUBLISHED and the remaining 34 as DRAFT.
        // A single batch must preserve all rows and each explicit disposition.
        $result = $this->importDocxRows(
            $fixture,
            $rows,
            'bulk-save-35-publish-and-draft',
            [1]
        );

        $this->assertSame(35, $result['imported']);
        $this->assertSame(35, $result['question_count']);
        $this->assertSame(1, $result['published']);
        $this->assertSame(34, $result['draft']);
        $this->assertSame(0, $result['needs_repair']);
        $this->assertCount(35, $result['question_ids']);
        $this->assertSame(35, DB::table('question_docx_import_items')->count());
        $publishedVersion = QuestionVersion::query()
            ->whereIn('question_id', $result['question_ids'])
            ->where('status', 'PUBLISHED')
            ->sole();
        $this->assertSame(1, DB::table('question_version_curriculum_mappings')
            ->where('question_version_id', $publishedVersion->id)
            ->where('mapping_role', 'CP')->count());
        $this->assertSame(2, DB::table('question_version_tenant_outcome_mappings')
            ->where('question_version_id', $publishedVersion->id)->count());
        $this->assertSame(34, QuestionVersion::query()
            ->whereIn('question_id', $result['question_ids'])
            ->where('status', 'DRAFT')
            ->count());
    }

    public function test_docx_import_persists_valid_cp_tp_and_atp_mapping_relations_with_stale_snapshot(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        // Reproduce the production regression: the active subject node is valid,
        // but the historical assignment snapshot still references a deleted ID.
        $snapshot = (array) $fixture['assignment']->curriculum_context_snapshot;
        $snapshot['subject']['official_structure_id'] = '00000000-0000-4000-8000-000000000000';
        $fixture['assignment']->forceFill(['curriculum_context_snapshot' => $snapshot])->save();

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow([
                'cp_ids' => [$mapping['cp']->id],
                'outcome_ids' => [$mapping['tp']->id, $mapping['atp']->id],
            ]),
        ], 'valid-cp-tp-atp-stale-snapshot');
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
        $this->assertSame(25, DB::table('question_version_structure_mappings')
            ->where('question_version_id', $version->id)->count());

        foreach ([$mapping['tp'], $mapping['atp']] as $outcome) {
            $verifiedRoles = LearningOutcomeStructureMapping::query()
                ->where('tenant_learning_outcome_id', $outcome->id)
                ->pluck('mapping_role')
                ->all();

            $this->assertContains('PANCA_CINTA', $verifiedRoles);
            $this->assertContains('PM_PRINCIPLE', $verifiedRoles);
            $this->assertContains('DIMENSI_PROFIL_LULUSAN', $verifiedRoles);
        }
        $this->assertSame(1, DB::table('question_docx_import_batches')->where('id', data_get($version->metadata, 'docx_import.batch_id'))->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    public function test_docx_import_rejects_batch_when_one_main_subject_outcome_lacks_a_required_framework_role(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);

        LearningOutcomeStructureMapping::query()
            ->where('tenant_learning_outcome_id', $mapping['atp']->id)
            ->where('mapping_role', 'DIMENSI_PROFIL_LULUSAN')
            ->delete();

        $this->actingAs($fixture['user']);

        try {
            $this->importDocxRows($fixture, [
                $this->docxDraftRow([
                    'cp_ids' => [$mapping['cp']->id],
                    'outcome_ids' => [$mapping['tp']->id, $mapping['atp']->id],
                ]),
            ], 'one-outcome-missing-framework-role');
            $this->fail('A TP/ATP without every verified framework role must reject the entire DOCX batch.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('selectedOutcomeIds', $exception->errors());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
    }

    public function test_docx_mulok_question_without_official_mapping_is_saved_as_pending_teacher(): void
    {
        $fixture = $this->createGuruAssignment();
        $fixture['subject']->forceFill(['subject_category' => 'MULOK'])->save();
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow(),
        ], 'mulok-manual-curriculum-no-official-mapping');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')->where('question_version_id', $version->id)->count());
    }

    public function test_docx_import_without_cp_tp_is_saved_as_pending_teacher(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow(),
        ], 'empty-curriculum-mapping');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(0, DB::table('question_version_structure_mappings')->where('question_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('question_id', $version->question_id)->count());
    }

    public function test_question_bank_publication_returns_422_for_pending_teacher_mapping(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        // A partial CP-only pair is an integrity error and rolls back the import.
        try {
            $this->importDocxRows($fixture, [
                $this->docxDraftRow([
                    'cp_ids' => [(string) $mapping['cp']->id],
                    'outcome_ids' => [],
                ]),
            ], 'partial-cp-only-pair');
            $this->fail('A partial CP/TP mapping must be rejected before any import rows persist.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('curriculumMapping', $exception->errors());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());

        // An entirely unmapped row remains a valid teacher-review draft.
        $result = $this->importDocxRows($fixture, [
            $this->docxDraftRow(),
        ], 'pending-teacher-publication-blocked');
        $version = $this->draftVersionFromImport($result);

        $this->assertSame('DRAFT', $version->status);
        $this->assertSame('PENDING_TEACHER', data_get($version->metadata, 'curriculum_mapping.status'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')
            ->where('question_version_id', $version->id)->count());

        Livewire::test(QuestionBank::class)
            ->call('publishQuestion', $version->question_id)
            ->assertHasNoErrors();
        $this->assertSame('DRAFT', $version->fresh()->status);
        $this->assertSame('DRAFT', $version->question()->firstOrFail()->status);
    }

    public function test_question_bank_single_save_accepts_valid_mapping_and_unmapped_question(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        $snapshot = (array) $fixture['assignment']->curriculum_context_snapshot;
        $snapshot['subject']['official_structure_id'] = '00000000-0000-4000-8000-000000000000';
        $fixture['assignment']->forceFill(['curriculum_context_snapshot' => $snapshot])->save();

        Livewire::test(QuestionBank::class)
            ->call('openCreateModal')
            ->set('questionCode', 'QB-CURRICULUM-MAPPED-001')
            ->set('stem', 'Jelaskan konsep dasar bilangan dan operasi hitung.')
            ->set('optionA', 'Pilihan benar')
            ->set('optionB', 'Pilihan salah')
            ->set('correctOption', 'A')
            ->set('selectedCpIds', [(string) $mapping['cp']->id])
            ->set('selectedOutcomeIds', [(string) $mapping['tp']->id])
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $mappedQuestion = Question::query()->where('question_code', 'QB-CURRICULUM-MAPPED-001')->firstOrFail();
        $mappedVersion = $mappedQuestion->currentVersion;
        $this->assertSame(1, DB::table('question_version_curriculum_mappings')
            ->where('question_version_id', $mappedVersion->id)
            ->where('multi_learning_outcome_id', $mapping['cp']->id)->count());
        $this->assertSame(1, DB::table('question_version_tenant_outcome_mappings')
            ->where('question_version_id', $mappedVersion->id)
            ->where('tenant_learning_outcome_id', $mapping['tp']->id)->count());

        Livewire::test(QuestionBank::class)
            ->call('openCreateModal')
            ->set('questionCode', 'QB-CURRICULUM-UNMAPPED-001')
            ->set('stem', 'Jelaskan pengertian bilangan asli.')
            ->set('optionA', 'Pilihan benar')
            ->set('optionB', 'Pilihan salah')
            ->set('correctOption', 'A')
            ->set('selectedCpIds', [])
            ->set('selectedOutcomeIds', [])
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $unmappedQuestion = Question::query()->where('question_code', 'QB-CURRICULUM-UNMAPPED-001')->firstOrFail();
        $unmappedVersion = $unmappedQuestion->currentVersion;
        $this->assertSame('NOT_MAPPED', data_get($unmappedVersion->metadata, 'curriculum_mapping.status'));
        $this->assertSame(0, DB::table('question_version_curriculum_mappings')
            ->where('question_version_id', $unmappedVersion->id)->count());
        $this->assertSame(0, DB::table('question_version_tenant_outcome_mappings')
            ->where('question_version_id', $unmappedVersion->id)->count());
    }

    public function test_verified_cp_remains_available_when_integrated_framework_registry_is_incomplete(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        // Make the package incomplete without changing the verified CP artifact.
        $mapping['frameworkNodes']['PANCA_CINTA'][0]->forceFill(['status' => 'INACTIVE'])->save();

        $options = app(\App\Services\Questions\CurriculumAutoMappingResolver::class)
            ->validatedOptionsForAssignment($fixture['assignment']->fresh());

        $this->assertContains(
            (string) $mapping['cp']->id,
            array_column($options['cp_options'], 'id'),
            'Panca Cinta completeness must not hide an independently verified official CP.'
        );
    }

    public function test_docx_import_with_registration_version_mismatch_is_rejected_and_rolls_back_batch_ledger(): void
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

        try {
            $this->importDocxRows($fixture, [
                $this->docxDraftRow([
                    'cp_ids' => [$mapping['cp']->id],
                    // Registration validation runs before any outcome lookup; a UUID
                    // sentinel avoids creating assignment-bound children whose FK
                    // correctly prevents changing the assignment's registration.
                    'outcome_ids' => [(string) \Illuminate\Support\Str::uuid()],
                ]),
            ], 'registration-version-mismatch');
            $this->fail('A registration/version mismatch must be rejected, not persisted as PENDING_TEACHER.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('curriculumMapping', $exception->errors());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
    }

    public function test_docx_import_rejects_outcome_with_unselected_parent_cp_and_rolls_back_batch(): void
    {
        $fixture = $this->createGuruAssignment();
        $mapping = $this->seedDocxCurriculumMapping($fixture);
        $this->actingAs($fixture['user']);

        try {
            $this->importDocxRows($fixture, [
                $this->docxDraftRow([
                    'cp_ids' => [$mapping['otherCp']->id],
                    'outcome_ids' => [$mapping['tp']->id],
                ]),
            ], 'wrong-parent-cp');
            $this->fail('An outcome whose parent CP is not selected must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('selectedOutcomeIds', $exception->errors());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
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
                throw new QueryException(
                    'mysql',
                    $query->sql,
                    $query->bindings,
                    new \PDOException('Injected SQL failure after media attachment.')
                );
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
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Injected SQL failure after media attachment.', $exception->getMessage());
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
