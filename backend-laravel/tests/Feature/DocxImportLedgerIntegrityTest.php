<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Questions\DocxQuestionDraftImporter;
use App\Services\Questions\DocxQuestionMediaExtractor;
use App\Services\Questions\DocxQuestionParser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Livewire\Livewire;
use Tests\TestCase;

class DocxImportLedgerIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_structural_repair_preserves_original_batch_payload_and_provenance(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('a', 64);
        $sourceRow = [
            'source_number' => 12,
            'source_locator' => ['sequence' => 12, 'kind' => 'paragraph', 'block_index' => 4],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah hasil 2 + 2?',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Empat', 'is_correct' => false],
            ],
            'statements' => [],
            'default_points' => 100,
            'explanation' => null,
            'answer_key_confirmed' => false,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];

        $imported = app(DocxQuestionDraftImporter::class)->import(
            [$sourceRow],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(1, $imported['imported']);
        $this->assertSame(0, $imported['question_count']);
        $this->assertSame(1, $imported['needs_repair']);
        $this->assertSame(0, Question::query()->count());

        $batch = DB::table('question_docx_import_batches')->where('file_sha256', $sourceHash)->sole();
        $item = DB::table('question_docx_import_items')->where('batch_id', $batch->id)->sole();
        $originalPayload = (string) $item->source_payload;

        $this->assertSame('NEEDS_REPAIR', $item->state);
        $this->assertNull($item->question_id);

        try {
            app(DocxQuestionDraftImporter::class)->import(
                [$sourceRow],
                $sourceHash,
                (string) $fixture['assignment']->id,
                [],
                [],
                null,
                null,
                null,
                []
            );
            $this->fail('Importing the same DOCX content into the same assignment must be idempotently rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('sudah pernah diimpor', (string) collect($exception->errors())->flatten()->first());
        }

        $repaired = app(DocxQuestionDraftImporter::class)->repairItem((string) $item->id, [
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah hasil 2 + 2?',
            'difficulty' => 'MEDIUM',
            'default_points' => 100,
            'explanation' => '',
            'answer_key_confirmed' => true,
            'options' => [
                ['option_key' => 'A', 'content' => 'Empat', 'is_correct' => true, 'source_fragments' => []],
                ['option_key' => 'B', 'content' => 'Lima', 'is_correct' => false, 'source_fragments' => []],
            ],
            'statements' => [],
        ]);

        $questionId = (string) $repaired['question_id'];
        $this->assertSame('DRAFT_BY_CHOICE', $repaired['state']);
        $this->assertSame(1, Question::query()->count());
        $this->assertSame(1, QuestionVersion::query()->count());
        $this->assertSame(2, QuestionOption::query()->count());

        $itemAfter = DB::table('question_docx_import_items')->where('id', $item->id)->firstOrFail();
        $this->assertSame($originalPayload, (string) $itemAfter->source_payload);
        $this->assertSame('DRAFT_BY_CHOICE', $itemAfter->state);
        $this->assertSame($questionId, (string) $itemAfter->question_id);
        $this->assertNotNull($itemAfter->repaired_payload);
        $this->assertSame((string) $fixture['user']->id, (string) $itemAfter->repaired_by);
        $this->assertNotNull($itemAfter->repaired_at);

        $repairedPayload = json_decode((string) $itemAfter->repaired_payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(12, (int) $repairedPayload['source_locator']['sequence']);
        $this->assertSame('Berapakah hasil 2 + 2?', $repairedPayload['stem']);

        $version = QuestionVersion::query()->where('question_id', $questionId)->sole();
        $this->assertSame((string) $batch->id, (string) data_get($version->metadata, 'docx_import.batch_id'));
        $this->assertSame(12, (int) data_get($version->metadata, 'docx_import.source_sequence'));
        $this->assertSame($sourceHash, data_get($version->metadata, 'source_file_sha256'));
        $this->assertSame(12, (int) data_get($version->metadata, 'source_locator.sequence'));

        $bank = Livewire::test(QuestionBank::class)
            ->call('openEditModal', $questionId)
            ->set('stem', 'Berapakah hasil 2 + 2? (revisi Guru)')
            ->call('saveQuestion')
            ->assertHasNoErrors();

        $itemAfterEdit = DB::table('question_docx_import_items')->where('id', $item->id)->firstOrFail();
        $this->assertSame('DRAFT_BY_CHOICE', $itemAfterEdit->state, 'Editing a draft by choice must not relabel it as a repair.');
        $editedPayload = json_decode((string) $itemAfterEdit->repaired_payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Berapakah hasil 2 + 2? (revisi Guru)', $editedPayload['stem']);

        $bank->call('publishQuestion', $questionId, false)->assertHasNoErrors();

        $itemAfterPublish = DB::table('question_docx_import_items')->where('id', $item->id)->firstOrFail();
        $this->assertSame('PUBLISHED_READY', $itemAfterPublish->state);
        $publishedVersion = QuestionVersion::query()->where('question_id', $questionId)->sole();
        $this->assertSame('PUBLISHED_READY', data_get($publishedVersion->metadata, 'docx_import.state'));
        $this->assertSame('PUBLISHED', $publishedVersion->status);
        $this->assertSame('PUBLISHED', Question::query()->whereKey($questionId)->value('status'));

        $this->assertSame(1, DB::table('question_docx_import_batches')->count(), 'Only the original source batch must remain.');
        $this->assertSame(1, DB::table('question_docx_import_items')->count(), 'Only the original source ledger item must remain.');
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'QUESTION_IMPORTED_FROM_DOCX',
            'entity_id' => $questionId,
        ]);

        $repairEvent = AuditLog::query()->where('action', 'QUESTION_DOCX_ITEM_REPAIRED')->sole();
        $this->assertSame((string) $item->id, (string) $repairEvent->entity_id);
        $this->assertSame($sourceHash, $repairEvent->new_values['source_file_sha256'] ?? null);
        $this->assertSame((string) $batch->id, (string) $repairEvent->new_values['batch_id']);
        $this->assertSame(12, (int) $repairEvent->new_values['source_sequence']);

        try {
            DB::table('question_docx_import_batches')->where('id', $batch->id)->delete();
            $this->fail('A source batch with ledger items must not cascade-delete its import history.');
        } catch (QueryException) {
            $preservedItem = DB::table('question_docx_import_items')
                ->where('id', $item->id)
                ->where('batch_id', $batch->id)
                ->first();

            $this->assertNotNull($preservedItem, 'The original DOCX source ledger item must remain after batch deletion is rejected.');
            $this->assertSame($originalPayload, (string) $preservedItem->source_payload);
        }

        try {
            app(DocxQuestionDraftImporter::class)->repairItem((string) $item->id, []);
            $this->fail('A repaired ledger item must not be materialized a second time.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(1, Question::query()->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->count());

        $this->assertMigrationDownBlocked(
            '2026_12_02_010001_create_question_docx_import_items_table.php',
            'DOCX source ledger'
        );
        $this->assertMigrationDownBlocked(
            '2026_12_02_010002_add_repair_payload_to_question_docx_import_items.php',
            'DOCX repair history'
        );
        $this->assertMigrationDownBlocked(
            '2026_11_25_020001_add_question_version_metadata_and_docx_import_batches.php',
            'question provenance'
        );

        $preservedItemAfterRollbackChecks = DB::table('question_docx_import_items')
            ->where('id', $item->id)
            ->where('batch_id', $batch->id)
            ->first();
        $this->assertNotNull($preservedItemAfterRollbackChecks);
        $this->assertSame($originalPayload, (string) $preservedItemAfterRollbackChecks->source_payload);
        $this->assertDatabaseHas('question_docx_import_batches', ['id' => $batch->id, 'file_sha256' => $sourceHash]);
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('question_versions', 'metadata'));
    }

    public function test_media_bearing_repair_item_is_blocked_without_mutating_ledger(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('c', 64);
        $sourceRow = [
            'source_number' => 4,
            'source_locator' => ['sequence' => 4, 'kind' => 'paragraph', 'block_index' => 2],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Perhatikan gambar berikut.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan awal', 'is_correct' => false],
            ],
            'statements' => [],
            'default_points' => 100,
            'explanation' => null,
            'answer_key_confirmed' => false,
            'source_fragments' => [
                ['kind' => 'IMAGE_REFERENCE', 'xml' => '<a:blip r:embed="rIdImage1"/>'],
            ],
            'blocked_features' => ['UNSUPPORTED_IMAGE_MEDIA'],
            'source_review_required' => true,
            'source_review_reasons' => ['Media DOCX belum dipulihkan.'],
            'import_action' => 'DRAFT',
            'included' => true,
        ];

        $imported = app(DocxQuestionDraftImporter::class)->import(
            [$sourceRow],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(1, $imported['imported']);
        $this->assertSame(1, $imported['needs_repair']);
        $this->assertSame(0, Question::query()->count());

        $batch = DB::table('question_docx_import_batches')
            ->where('file_sha256', $sourceHash)
            ->sole();
        $item = DB::table('question_docx_import_items')
            ->where('batch_id', $batch->id)
            ->sole();
        $originalPayload = (string) $item->source_payload;

        $this->assertSame('NEEDS_REPAIR', $item->state);
        $this->assertNull($item->question_id);

        try {
            app(DocxQuestionDraftImporter::class)->repairItem((string) $item->id, [
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'Perhatikan gambar berikut.',
                'difficulty' => 'MEDIUM',
                'default_points' => 100,
                'explanation' => '',
                'answer_key_confirmed' => true,
                'options' => [
                    ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => true, 'source_fragments' => []],
                    ['option_key' => 'B', 'content' => 'Pilihan B', 'is_correct' => false, 'source_fragments' => []],
                ],
                'statements' => [],
            ]);
            $this->fail('Repair must remain blocked while the original DOCX image relationship is unresolved.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $itemAfter = DB::table('question_docx_import_items')->where('id', $item->id)->firstOrFail();
        $this->assertSame($originalPayload, (string) $itemAfter->source_payload);
        $this->assertSame('NEEDS_REPAIR', $itemAfter->state);
        $this->assertNull($itemAfter->question_id);
        $this->assertNull($itemAfter->repaired_payload);
        $this->assertNull($itemAfter->repaired_by);
        $this->assertNull($itemAfter->repaired_at);
        $this->assertSame(0, Question::query()->count());
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'QUESTION_DOCX_ITEM_REPAIRED')->count());
    }

    public function test_import_ledger_preserves_mixed_rows_when_source_sequences_collide(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $validRow = [
            'source_number' => 1,
            'source_locator' => ['sequence' => 5, 'kind' => 'paragraph', 'block_index' => 1],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah hasil 3 + 4?',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Tujuh', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Delapan', 'is_correct' => false],
            ],
            'statements' => [],
            'default_points' => 100,
            'explanation' => null,
            'answer_key_confirmed' => true,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];
        $duplicateInvalidRow = [
            'source_number' => 2,
            'source_locator' => ['sequence' => 5, 'kind' => 'paragraph', 'block_index' => 2],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => '',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => false],
            ],
            'statements' => [],
            'default_points' => 100,
            'explanation' => null,
            'answer_key_confirmed' => false,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];
        $missingSequenceInvalidRow = [
            'source_number' => 3,
            'source_locator' => ['kind' => 'paragraph', 'block_index' => 3],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => '',
            'difficulty' => 'MEDIUM',
            'options' => [],
            'statements' => [],
            'default_points' => 100,
            'explanation' => null,
            'answer_key_confirmed' => false,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];

        $result = app(DocxQuestionDraftImporter::class)->import(
            [$validRow, $duplicateInvalidRow, $missingSequenceInvalidRow],
            str_repeat('b', 64),
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(3, $result['imported']);
        $this->assertSame(1, $result['question_count']);
        $this->assertSame(1, $result['draft']);
        $this->assertSame(2, $result['needs_repair']);
        $this->assertSame(1, Question::query()->count());

        $batch = DB::table('question_docx_import_batches')
            ->where('file_sha256', str_repeat('b', 64))
            ->sole();
        $items = DB::table('question_docx_import_items')
            ->where('batch_id', $batch->id)
            ->orderBy('source_question_number')
            ->get();

        $this->assertCount(3, $items);
        $this->assertSame([5, 6, 7], $items->pluck('source_sequence')->map(fn ($value): int => (int) $value)->all());
        $this->assertSame(3, $items->pluck('source_sequence')->unique()->count());

        $validItem = $items->firstWhere('source_question_number', 1);
        $duplicateItem = $items->firstWhere('source_question_number', 2);
        $missingSequenceItem = $items->firstWhere('source_question_number', 3);

        $this->assertNotNull($validItem->question_id);
        $this->assertSame('DRAFT_BY_CHOICE', $validItem->state);
        $this->assertNull($duplicateItem->question_id);
        $this->assertSame('NEEDS_REPAIR', $duplicateItem->state);
        $this->assertNull($missingSequenceItem->question_id);
        $this->assertSame('NEEDS_REPAIR', $missingSequenceItem->state);

        $duplicatePayload = json_decode((string) $duplicateItem->source_payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(5, (int) $duplicatePayload['source_locator']['reported_sequence']);
        $this->assertTrue($duplicatePayload['source_review_required']);
        $this->assertNotEmpty(json_decode((string) $duplicateItem->repair_reasons, true, 512, JSON_THROW_ON_ERROR));

        $missingPayload = json_decode((string) $missingSequenceItem->source_payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(7, (int) $missingPayload['source_locator']['sequence']);
        $this->assertSame(3, DB::table('question_docx_import_items')->where('batch_id', $batch->id)->count());
    }

    public function test_shared_docx_stimulus_is_persisted_on_each_imported_question_version(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $stimulus = [
            'id' => 'STIMULUS-MANGROVE',
            'content' => 'Mengenal Hutan Mangrove dan Perannya bagi Pesisir' . "\n"
                . 'Hutan mangrove tumbuh di wilayah pantai.' . "\n"
                . 'Akar mangrove membantu melindungi pesisir.',
            'scope' => 'SHARED',
            'source' => ['sequence' => 1, 'kind' => 'paragraph'],
        ];
        $questions = [];
        foreach ([1, 2] as $sequence) {
            $questions[] = [
                'source_number' => $sequence,
                'source_locator' => ['sequence' => $sequence + 3, 'kind' => 'paragraph'],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => $sequence === 1
                    ? 'Ide pokok pada teks tersebut adalah ....'
                    : 'Apa manfaat akar mangrove pada bacaan tersebut?',
                'difficulty' => 'MEDIUM',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Melindungi pesisir', 'is_correct' => true],
                    ['option_key' => 'B', 'content' => 'Membuat hujan', 'is_correct' => false],
                ],
                'statements' => [],
                'stimulus' => $stimulus,
                'default_points' => 50,
                'explanation' => null,
                'answer_key_confirmed' => true,
                'source_review_required' => false,
                'source_review_reasons' => [],
                'blocked_features' => [],
                'import_action' => 'DRAFT',
                'included' => true,
            ];
        }

        $result = app(DocxQuestionDraftImporter::class)->import(
            $questions,
            str_repeat('d', 64),
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(2, $result['imported']);
        $this->assertSame(2, $result['question_count']);
        $versions = QuestionVersion::query()
            ->whereIn('question_id', Question::query()->pluck('id'))
            ->orderBy('question_id')
            ->get();

        $this->assertCount(2, $versions);
        $sharedStimuli = $versions->map(fn (QuestionVersion $version): array => data_get($version->metadata, 'shared_stimulus', []));
        foreach ($sharedStimuli as $savedStimulus) {
            $this->assertSame('STIMULUS-MANGROVE', $savedStimulus['source_group_key'] ?? null);
            $this->assertSame($stimulus['content'], $savedStimulus['content'] ?? null);
            $this->assertSame(hash('sha256', $stimulus['content']), $savedStimulus['content_sha256'] ?? null);
        }
        $this->assertSame(
            $sharedStimuli->first()['group_id'] ?? null,
            $sharedStimuli->last()['group_id'] ?? null,
            'Questions in one reading group must persist the same shared-stimulus identity.'
        );
    }

    
    public function test_rebalance_uses_only_included_questions_and_preserves_manual_weights(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $test = Livewire::test(QuestionDocxImport::class);
        $component = $test->instance();
        $property = new \ReflectionProperty(QuestionDocxImport::class, 'questions');
        $property->setAccessible(true);
        $property->setValue($component, [
            ['source_locator' => ['sequence' => 1], 'source_section' => 'Matematika', 'included' => true, 'default_points' => 0, 'default_points_manual' => false],
            ['source_locator' => ['sequence' => 2], 'source_section' => 'Matematika', 'included' => true, 'default_points' => 20, 'default_points_manual' => false],
            ['source_locator' => ['sequence' => 3], 'source_section' => 'Matematika', 'included' => false, 'default_points' => 25, 'default_points_manual' => false],
            ['source_locator' => ['sequence' => 4], 'source_section' => 'IPAS', 'included' => true, 'default_points' => 40, 'default_points_manual' => false],
        ]);
        $component->hasPreview = true;
        $component->requiresSectionSplit = true;
        $component->selectedSection = 'Matematika';

        $component->updateQuestionField(0, 'default_points', 30);

        $questions = $property->getValue($component);
        $this->assertSame(30.0, (float) $questions[0]['default_points']);
        $this->assertSame(70.0, (float) $questions[1]['default_points']);
        $this->assertSame(25.0, (float) $questions[2]['default_points'], 'Unchecked rows must not be rebalanced.');
        $this->assertSame(40.0, (float) $questions[3]['default_points'], 'Other sections must remain untouched.');
        $this->assertSame(100.0, (float) $questions[0]['default_points'] + (float) $questions[1]['default_points']);
    }

    public function test_importer_rejects_missing_included_flag_instead_of_defaulting_to_selected(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $row = [
            'source_number' => 1,
            'source_locator' => ['sequence' => 1],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Soal tanpa status pilihan.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Benar', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Salah', 'is_correct' => false],
            ],
            'default_points' => 100,
            'answer_key_confirmed' => true,
            'import_action' => 'DRAFT',
        ];

        try {
            app(DocxQuestionDraftImporter::class)->import(
                [$row],
                str_repeat('e', 64),
                (string) $fixture['assignment']->id,
                [],
                [],
                null,
                null,
                null,
                []
            );
            $this->fail('A row without an explicit included=true flag must not be imported.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Pilih minimal satu soal', (string) collect($exception->errors())->flatten()->first());
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
    }

    public function test_import_persists_option_order_and_explicit_answer_keys_for_pg_pgk_and_true_false(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $base = [
            'difficulty' => 'MEDIUM',
            'statements' => [],
            'default_points' => 10,
            'explanation' => null,
            'answer_key_confirmed' => true,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];
        $rows = [
            array_merge($base, [
                'source_number' => 1,
                'source_locator' => ['sequence' => 1],
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => 'PG',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Satu', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => 'Dua', 'is_correct' => true],
                    ['option_key' => 'C', 'content' => 'Tiga', 'is_correct' => false],
                ],
            ]),
            array_merge($base, [
                'source_number' => 2,
                'source_locator' => ['sequence' => 2],
                'question_type' => 'MULTIPLE_RESPONSE',
                'stem' => 'PGK',
                'options' => [
                    ['option_key' => 'A', 'content' => 'Satu', 'is_correct' => true],
                    ['option_key' => 'B', 'content' => 'Dua', 'is_correct' => false],
                    ['option_key' => 'C', 'content' => 'Tiga', 'is_correct' => true],
                ],
            ]),
            array_merge($base, [
                'source_number' => 3,
                'source_locator' => ['sequence' => 3],
                'question_type' => 'TRUE_FALSE',
                'stem' => 'Benar atau salah',
                'options' => [
                    ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => true],
                ],
            ]),
        ];

        $result = app(DocxQuestionDraftImporter::class)->import(
            $rows,
            str_repeat('f', 64),
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(3, $result['question_count']);
        $versions = QuestionVersion::query()->orderBy('question_type')->get()->keyBy('question_type');
        $this->assertSame(['A', 'B', 'C'], QuestionOption::query()
            ->where('question_version_id', $versions['MULTIPLE_CHOICE']->id)->orderBy('sequence')->pluck('option_key')->all());
        $this->assertSame(['B'], QuestionOption::query()
            ->where('question_version_id', $versions['MULTIPLE_CHOICE']->id)->where('is_correct', true)->orderBy('sequence')->pluck('option_key')->all());
        $this->assertSame(['A', 'B', 'C'], QuestionOption::query()
            ->where('question_version_id', $versions['MULTIPLE_RESPONSE']->id)->orderBy('sequence')->pluck('option_key')->all());
        $this->assertSame(['A', 'C'], QuestionOption::query()
            ->where('question_version_id', $versions['MULTIPLE_RESPONSE']->id)->where('is_correct', true)->orderBy('sequence')->pluck('option_key')->all());
        $this->assertSame(['A', 'B'], QuestionOption::query()
            ->where('question_version_id', $versions['TRUE_FALSE']->id)->orderBy('sequence')->pluck('option_key')->all());
        $this->assertSame(['B'], QuestionOption::query()
            ->where('question_version_id', $versions['TRUE_FALSE']->id)->where('is_correct', true)->orderBy('sequence')->pluck('option_key')->all());
    }

    public function test_mapping_failure_rolls_back_entire_docx_batch_and_new_media(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        Storage::fake('local');
        $legacyPath = 'private/tenants/' . $fixture['tenant']->id . '/media/legacy-before-mapping.png';
        Storage::disk('local')->put($legacyPath, 'keep-this-file');

        $docxPath = tempnam(sys_get_temp_dir(), 'docx-mapping-rollback-');
        $this->assertNotFalse($docxPath);
        file_put_contents($docxPath, 'test-docx-container');
        $payload = [
            'bytes' => 'new-media-before-mapping-failure',
            'extension' => 'png',
            'mime_type' => 'image/png',
            'file_size' => 32,
            'sha256' => str_repeat('a', 64),
            'source_target' => 'word/media/image1.png',
            'relationship_id' => 'rId1',
        ];
        $extractor = \Mockery::mock(new DocxQuestionMediaExtractor());
        $extractor->shouldReceive('extractForQuestions')->once()->andReturn([1 => [0 => $payload]]);
        $this->app->instance(DocxQuestionMediaExtractor::class, $extractor);

        $mapping = \Mockery::mock(\App\Services\TeacherPortal\QuestionVersionCurriculumMappingService::class);
        $mapping->shouldReceive('sync')->once()->andThrow(
            new RuntimeException('Forced mapping persistence failure.')
        );
        $this->app->instance(\App\Services\TeacherPortal\QuestionVersionCurriculumMappingService::class, $mapping);

        $row = [
            'source_number' => 1,
            'source_locator' => ['sequence' => 1],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Perhatikan gambar.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Benar', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Salah', 'is_correct' => false],
            ],
            'statements' => [],
            'source_fragments' => [['kind' => 'IMAGE_REFERENCE', 'xml' => '<a:blip r:embed="rId1"/>']],
            'default_points' => 100,
            'answer_key_confirmed' => true,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'mapping_manual' => true,
            'mapping_cp_ids' => ['requested-cp'],
            'mapping_outcome_ids' => ['requested-tp'],
            'import_action' => 'DRAFT',
            'included' => true,
        ];

        try {
            app(DocxQuestionDraftImporter::class)->import(
                [$row],
                str_repeat('2', 64),
                (string) $fixture['assignment']->id,
                [],
                [],
                null,
                null,
                $docxPath,
                []
            );
            $this->fail('A requested mapping failure must roll back the entire DOCX batch.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Forced mapping persistence failure.', $exception->getMessage());
        } finally {
            @unlink($docxPath);
        }

        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, QuestionOption::query()->count());
        $this->assertSame(0, DB::table('media_assets')->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
        $mediaFiles = Storage::disk('local')->allFiles('private/tenants/' . $fixture['tenant']->id . '/media');
        $this->assertSame([$legacyPath], $mediaFiles);
        $this->assertSame('keep-this-file', Storage::disk('local')->get($legacyPath));
    }

    public function test_import_rollback_removes_new_media_but_preserves_preexisting_media_file(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        Storage::fake('local');
        $legacyPath = 'private/tenants/' . $fixture['tenant']->id . '/media/legacy-existing.png';
        Storage::disk('local')->put($legacyPath, 'legacy-media');

        $docxPath = tempnam(sys_get_temp_dir(), 'docx-media-rollback-');
        $this->assertNotFalse($docxPath);
        file_put_contents($docxPath, 'test-docx-container');
        $newPayload = [
            'bytes' => 'new-media-bytes',
            'extension' => 'png',
            'mime_type' => 'image/png',
            'file_size' => 15,
            'sha256' => hash('sha256', 'new-media-bytes'),
            'source_target' => 'word/media/image1.png',
            'relationship_id' => 'rId1',
        ];
        $extractor = \Mockery::mock(new DocxQuestionMediaExtractor());
        $extractor->shouldReceive('extractForQuestions')->once()->andReturn([1 => [0 => $newPayload]]);
        $this->app->instance(DocxQuestionMediaExtractor::class, $extractor);

        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('log')->once()->andThrow(new RuntimeException('force rollback after media write'));
        $this->app->instance(AuditService::class, $audit);

        $row = [
            'source_number' => 1,
            'source_locator' => ['sequence' => 1],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Perhatikan gambar.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Benar', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Salah', 'is_correct' => false],
            ],
            'statements' => [],
            'source_fragments' => [['kind' => 'IMAGE_REFERENCE', 'xml' => '<a:blip r:embed="rId1"/>']],
            'default_points' => 100,
            'answer_key_confirmed' => true,
            'source_review_required' => false,
            'source_review_reasons' => [],
            'blocked_features' => [],
            'mapping_manual' => true,
            'mapping_cp_ids' => [],
            'mapping_outcome_ids' => [],
            'import_action' => 'DRAFT',
            'included' => true,
        ];

        try {
            app(DocxQuestionDraftImporter::class)->import(
                [$row],
                str_repeat('1', 64),
                (string) $fixture['assignment']->id,
                [],
                [],
                null,
                null,
                $docxPath,
                []
            );
            $this->fail('The forced audit exception must roll back the import.');
        } catch (RuntimeException $exception) {
            $this->assertSame('force rollback after media write', $exception->getMessage());
        } finally {
            @unlink($docxPath);
        }

        $this->assertTrue(Storage::disk('local')->exists($legacyPath));
        $this->assertSame('legacy-media', Storage::disk('local')->get($legacyPath));
        $mediaFiles = Storage::disk('local')->allFiles('private/tenants/' . $fixture['tenant']->id . '/media');
        sort($mediaFiles);
        $this->assertSame([$legacyPath], $mediaFiles, 'Rollback must remove only files created by this import.');
        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, QuestionVersion::query()->count());
        $this->assertSame(0, QuestionOption::query()->count());
        $this->assertSame(0, DB::table('media_assets')->count());
        $this->assertSame(0, DB::table('question_docx_import_batches')->count());
        $this->assertSame(0, DB::table('question_docx_import_items')->count());
    }

    
    public function test_livewire_bulk_save_persists_mixed_published_and_draft_questions_atomically(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $mapping = $this->seedVerifiedDocxMapping($fixture);
        $parse = $this->docxParserResult([
            $this->validDocxParserQuestion(1),
            $this->validDocxParserQuestion(2),
        ]);
        $test = $this->startDocxPreview($parse, $parse);
        foreach ([0, 1] as $index) {
            $test->call('updateQuestionMapping', $index, 'cp', [$mapping['cp']->id])->assertHasNoErrors();
            $test->call('updateQuestionMapping', $index, 'outcome', [$mapping['tp']->id])->assertHasNoErrors();
        }

        $test->call('updateQuestionField', 0, 'answer_key_confirmed', true);
        $test->call('updateQuestionField', 0, 'publish_on_import', true);
        $test->call('updateQuestionField', 1, 'answer_key_confirmed', true);
        $test->call('updateQuestionField', 1, 'publish_on_import', false);
        $test->call('importQuestions')->assertHasNoErrors();

        $this->assertSame(2, Question::query()->count());
        $this->assertSame(1, Question::query()->where('status', 'PUBLISHED')->count());
        $this->assertSame(1, Question::query()->where('status', 'DRAFT')->count());
        $this->assertSame(1, QuestionVersion::query()->where('status', 'PUBLISHED')->count());
        $this->assertSame(1, QuestionVersion::query()->where('status', 'DRAFT')->count());
        $publishedVersion = QuestionVersion::query()->where('status', 'PUBLISHED')->sole();
        $this->assertDatabaseHas('question_version_curriculum_mappings', [
            'question_version_id' => $publishedVersion->id,
            'multi_learning_outcome_id' => $mapping['cp']->id,
            'mapping_role' => 'CP',
        ]);
        $this->assertDatabaseHas('question_version_tenant_outcome_mappings', [
            'question_version_id' => $publishedVersion->id,
            'tenant_learning_outcome_id' => $mapping['tp']->id,
            'mapping_role' => 'TP',
        ]);
        $this->assertSame(1, DB::table('question_docx_import_batches')->count());
        $this->assertSame(2, DB::table('question_docx_import_items')->count());
    }

    public function test_livewire_rejects_preview_and_fresh_parse_sequence_set_mismatch(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $first = $this->docxParserResult([ $this->validDocxParserQuestion(1) ]);
        $second = $this->docxParserResult([
            $this->validDocxParserQuestion(1),
            $this->validDocxParserQuestion(2),
        ]);
        $test = $this->startDocxPreview($first, $second);

        $test->call('updateQuestionField', 0, 'publish_on_import', false);
        $test->call('importQuestions')->assertHasErrors(['docx']);
        $this->assertSame(0, Question::query()->count());
    }

    public function test_livewire_maps_canonical_publication_exception_to_docx_validation_error(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $parse = $this->docxParserResult([$this->validDocxParserQuestion(1)]);
        $test = $this->startDocxPreview($parse, $parse);
        $test->call('updateQuestionField', 0, 'publish_on_import', false);

        $importer = \Mockery::mock(DocxQuestionDraftImporter::class);
        $importer->shouldReceive('import')->once()->andThrow(new HttpException(422, 'Publikasi ditolak oleh aturan Bank Soal.'));
        $this->app->instance(DocxQuestionDraftImporter::class, $importer);

        $test->call('importQuestions')->assertHasErrors(['docx']);
        $this->assertSame(0, Question::query()->count());
    }

    private function startDocxPreview(array $firstParse, array $secondParse)
    {
        $test = Livewire::test(QuestionDocxImport::class)
            ->set('file', UploadedFile::fake()->createWithContent(
                'regression.docx',
                file_get_contents(base_path('resources/templates/TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx'))
            ));
        $component = $test->instance();
        $fileHash = hash_file('sha256', $component->file->getRealPath());
        $firstParse['file_sha256'] = $fileHash;
        $secondParse['file_sha256'] = $fileHash;

        $parser = \Mockery::mock(DocxQuestionParser::class);
        $parser->shouldReceive('parse')->twice()->andReturn($firstParse, $secondParse);
        $this->app->instance(DocxQuestionParser::class, $parser);

        $test->call('preview')->assertHasNoErrors();

        return $test;
    }

    private function docxParserResult(array $questions): array
    {
        return [
            'total' => count($questions),
            'valid' => count($questions),
            'invalid' => 0,
            'questions' => $questions,
            'excluded_content' => [],
            'sections' => [],
            'requires_section_split' => false,
        ];
    }

    private function validDocxParserQuestion(int $sequence): array
    {
        return [
            'source_number' => $sequence,
            'source_locator' => ['sequence' => $sequence, 'kind' => 'paragraph', 'block_index' => $sequence],
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Pertanyaan ' . $sequence,
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan benar', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Pilihan salah', 'is_correct' => false],
            ],
            'statements' => [],
            'errors' => [],
            'source_answer_key' => ['status' => 'DETECTED_NEEDS_TEACHER_CONFIRMATION', 'text' => 'A'],
            'answer_key_confirmed' => false,
            'default_points' => 100,
            'source_fragments' => [],
            'blocked_features' => [],
        ];
    }

    private function assertMigrationDownBlocked(string $filename, string $message): void
    {
        $migration = require database_path('migrations/' . $filename);

        try {
            $migration->down();
            $this->fail('Migration rollback unexpectedly removed ' . $message . '.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to', $exception->getMessage());
        }
    }

    private function requireMySql8(): void
    {
        $this->assertSame('mysql', DB::getDriverName(), 'DOCX ledger integrity tests require MySQL 8.');
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsString('8.', $version);
    }


    /**
     * Build an isolated checksum-verified curriculum fixture for publication tests.
     * The provenance is explicitly synthetic and never represents a government artifact.
     */
    private function seedVerifiedDocxMapping(array $fixture): array
    {
        $tenant = $fixture['tenant'];
        $user = $fixture['user'];
        $assignment = $fixture['assignment'];
        $subject = $fixture['subject'];
        $fixtureKey = strtoupper(substr(hash('sha256', (string) $assignment->id), 0, 16));
        $curriculumPermission = \App\Models\Permission::firstOrCreate(
            ['name' => 'curriculum.manage'],
            ['label' => 'Kelola Pemetaan Kurikulum']
        );
        $fixture['role']->permissions()->syncWithoutDetaching([$curriculumPermission->id]);
        $payload = json_encode([
            'fixture_only' => true,
            'not_government_artifact' => true,
            'purpose' => 'DOCX publication mapping integration test',
            'assignment_id' => (string) $assignment->id,
        ], JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $payload);

        $source = \App\Models\CurriculumReferenceSource::create([
            'tenant_id' => $tenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'DOCX-VERIFIED-' . $fixtureKey,
            'title' => 'Synthetic checksum-verified DOCX test fixture',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:docx-verified:' . $fixtureKey,
            'checksum_sha256' => $checksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);
        $curriculum = \App\Models\MultiCurriculum::firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'KURIKULUM_MERDEKA'],
            ['name' => 'Kurikulum Merdeka (test fixture)', 'status' => 'ACTIVE']
        );
        $version = \App\Models\MultiCurriculumVersion::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'DOCX-VERIFIED-' . $fixtureKey,
            'title' => 'Synthetic verified DOCX fixture',
            'effective_year' => 2026,
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $phase = \App\Models\MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'node_type' => 'PHASE',
            'code' => 'FASE_C',
            'title' => 'Fase C (synthetic test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $subjectNode = \App\Models\MultiCurriculumStructure::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'parent_id' => $phase->id,
            'node_type' => 'SUBJECT',
            'code' => (string) ($subject->code ?: 'MATEMATIKA'),
            'title' => (string) $subject->name . ' (synthetic test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $frameworkNodes = [];
        foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $role) {
            $frameworkNodes[$role] = \App\Models\MultiCurriculumStructure::create([
                'tenant_id' => $tenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phase->id,
                'node_type' => $role,
                'code' => $role . '_DOCX_FIXTURE',
                'title' => $role . ' (synthetic test fixture)',
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'is_official' => true,
                'is_editable' => false,
            ]);
        }
        $registration = \App\Models\TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $fixture['phase']->forceFill(['code' => 'FASE_C'])->save();
        $fixture['grade']->forceFill(['level' => 5])->save();
        $assignment->forceFill([
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'curriculum_context_snapshot' => [
                'status' => 'ACTIVE',
                'phase' => ['code' => 'C'],
                'grade' => ['level' => 5],
                'curriculum_version_id' => $version->id,
                'curriculum_owner_id' => $tenant->id,
                'subject' => ['official_structure_id' => $subjectNode->id],
            ],
        ])->save();

        $cp = \App\Models\MultiLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'code' => 'CP-DOCX-' . $fixtureKey,
            'outcome_type' => 'CP',
            'description' => 'Capaian pembelajaran synthetic fixture',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'source_checksum' => $checksum,
            'is_official' => true,
            'is_editable' => false,
            'metadata' => ['grade_level' => '5', 'phase_code' => 'C', 'fixture_only' => true, 'not_government_artifact' => true],
        ]);
        $tp = \App\Models\TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'semester_id' => $assignment->semester_id,
            'parent_cp_id' => $cp->id,
            'outcome_type' => 'TP',
            'code' => 'TP-DOCX-' . $fixtureKey,
            'title' => 'Tujuan pembelajaran synthetic fixture',
            'description' => 'Assignment-bound TP for DOCX publication test',
            'sequence_number' => 1,
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
            'metadata' => ['grade_level' => '5', 'phase_code' => 'C', 'fixture_only' => true, 'not_government_artifact' => true],
        ]);
        $atp = \App\Models\TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'semester_id' => $assignment->semester_id,
            'parent_cp_id' => $cp->id,
            'parent_tp_id' => $tp->id,
            'outcome_type' => 'ATP',
            'code' => 'ATP-DOCX-' . $fixtureKey,
            'title' => 'Alur tujuan pembelajaran synthetic fixture',
            'description' => 'Assignment-bound ATP for DOCX publication test',
            'sequence_number' => 1,
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
            'metadata' => ['grade_level' => '5', 'phase_code' => 'C', 'fixture_only' => true, 'not_government_artifact' => true],
        ]);

        foreach ([$tp, $atp] as $outcome) {
            foreach ($frameworkNodes as $role => $node) {
                \App\Models\LearningOutcomeStructureMapping::create([
                    'tenant_id' => $tenant->id,
                    'tenant_learning_outcome_id' => $outcome->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $version->id,
                    'curriculum_owner_id' => $tenant->id,
                    'multi_curriculum_structure_id' => $node->id,
                    'mapping_role' => $role,
                    'weight' => 1,
                    'created_by' => $user->id,
                    'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
                ]);
            }
        }

        return compact('source', 'version', 'registration', 'subjectNode', 'cp', 'tp', 'atp');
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
            'name' => 'V-A-DOCX-LEDGER',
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
}
