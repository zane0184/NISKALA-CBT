<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\ExamManagement;
use App\Livewire\Admin\QuestionBank;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Livewire\Teacher\QuestionDocxImportRepair;
use App\Models\AcademicYear;
use App\Models\AssessmentTaxonomyOption;
use App\Models\AuditLog;
use App\Models\Curriculum;
use App\Models\Exam;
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
use App\Services\Questions\DocxQuestionDraftImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;
use Throwable;

class DocxRepairConcurrencyAndExamSnapshotIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_fifty_question_docx_import_keeps_livewire_state_under_50kb_and_publishes_every_question(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $mapping = $this->seedVerifiedDocxMapping($fixture);

        $paragraphs = [];
        for ($number = 1; $number <= 50; $number++) {
            $paragraphs[] = '<w:p><w:r><w:t>' . $number . '. [PG] Soal uji batch nomor ' . $number . '?</w:t></w:r></w:p>';
            $paragraphs[] = '<w:p><w:r><w:t>A. Jawaban benar ' . $number . '</w:t></w:r></w:p>';
            $paragraphs[] = '<w:p><w:r><w:t>B. Jawaban salah ' . $number . '</w:t></w:r></w:p>';
            $paragraphs[] = '<w:p><w:r><w:t>KUNCI: A</w:t></w:r></w:p>';
        }
        $docxPath = $this->createRawDocx($paragraphs);
        $upload = UploadedFile::fake()->createWithContent('batch-50.docx', (string) file_get_contents($docxPath));

        $component = Livewire::test(QuestionDocxImport::class)
            ->set('selectedAssignmentId', (string) $fixture['assignment']->id)
            ->set('file', $upload)
            ->call('preview')
            ->assertHasNoErrors()
            ->assertSet('hasPreview', true)
            ->assertSee('Soal uji batch nomor 1?')
            ->assertSee('Jawaban benar 1')
            ->assertSee('Kunci <strong>A</strong>', false);

        $instance = $component->instance();
        $this->assertCount(50, $instance->questionSummaries);
        $questionsProperty = new \ReflectionProperty($instance, 'questions');
        $this->assertFalse($questionsProperty->isPublic(), 'Full DOCX question details must never be a public Livewire property.');
        $publicState = [
            'selectedAssignmentId' => $instance->selectedAssignmentId,
            'selectedCpIds' => $instance->selectedCpIds,
            'selectedOutcomeIds' => $instance->selectedOutcomeIds,
            'questionSummaries' => $instance->questionSummaries,
            'batchToken' => $instance->batchToken,
            'excludedContent' => $instance->excludedContent,
            'summary' => $instance->summary,
            'sections' => $instance->sections,
            'requiresSectionSplit' => $instance->requiresSectionSplit,
            'selectedSection' => $instance->selectedSection,
            'previewHash' => $instance->previewHash,
            'previewAssignmentId' => $instance->previewAssignmentId,
            'previewToken' => $instance->previewToken,
            'previewMedia' => $instance->previewMedia,
            'hasPreview' => $instance->hasPreview,
            'batchCacheWarning' => $instance->batchCacheWarning,
        ];
        $this->assertLessThan(
            50 * 1024,
            strlen(json_encode($publicState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            'Livewire public component state must stay below 50 KB for a 50-question DOCX preview.'
        );

        $batchToken = (string) $component->instance()->batchToken;
        $cachedRows = Cache::get('teacher-docx-import:' . (string) $fixture['user']->id . ':' . $batchToken);
        $this->assertIsArray($cachedRows);
        $this->assertCount(50, $cachedRows);

        for ($index = 0; $index < 50; $index++) {
            $component->call('updateQuestionMapping', $index, 'cp', [$mapping['cp']->id])->assertHasNoErrors();
            $component->call('updateQuestionMapping', $index, 'outcome', [$mapping['tp']->id])->assertHasNoErrors();
        }
        $component->call('importQuestions')->assertHasNoErrors();

        $this->assertSame(50, Question::query()->count());
        $this->assertSame(50, QuestionVersion::query()->where('status', 'PUBLISHED')->count());
        $publishedVersions = QuestionVersion::query()->where('status', 'PUBLISHED')->get();
        $this->assertCount(50, $publishedVersions);
        foreach ($publishedVersions as $publishedVersion) {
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
        }
        $this->assertFalse(Cache::has('teacher-docx-import:' . (string) $fixture['user']->id . ':' . $batchToken));
    }

    public function test_docx_matching_and_short_answer_imports_publish_and_pass_exam_snapshot_validation(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);
        $mapping = $this->seedVerifiedDocxMapping($fixture);

        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
        $table = static function (array $rows): string {
            $xml = '<w:tbl>';
            foreach ($rows as $row) {
                $xml .= '<w:tr>';
                foreach ($row as $cell) {
                    $xml .= '<w:tc><w:p><w:r><w:t xml:space="preserve">'
                        . htmlspecialchars((string) $cell, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                        . '</w:t></w:r></w:p></w:tc>';
                }
                $xml .= '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };

        $docxPath = $this->createRawDocx([
            $p('(MATCHING) Pasangkan operasi hitung dengan hasilnya.'),
            $table([
                ['Premis', 'Pasangan'],
                ['2 + 2', '4'],
                ['3 + 3', '6'],
            ]),
            $p('2. (ISIAN SINGKAT) Ibu kota Indonesia adalah ....'),
            $p('Jawaban: Jakarta'),
        ]);

        $parsed = app(\App\Services\Questions\DocxQuestionParser::class)->parse($docxPath);
        $this->assertSame(2, $parsed['total']);
        $this->assertSame('MATCHING', $parsed['questions'][0]['question_type']);
        $this->assertSame([
            ['key' => 'P1', 'left' => '2 + 2', 'right' => '4'],
            ['key' => 'P2', 'left' => '3 + 3', 'right' => '6'],
        ], $parsed['questions'][0]['matching_pairs']);
        $this->assertSame('SHORT_ANSWER', $parsed['questions'][1]['question_type']);
        $this->assertSame('Jakarta', $parsed['questions'][1]['source_answer_key']['text']);

        $upload = UploadedFile::fake()->createWithContent(
            'matching-short.docx',
            (string) file_get_contents($docxPath)
        );
        $import = Livewire::test(QuestionDocxImport::class)
            ->set('selectedAssignmentId', (string) $fixture['assignment']->id)
            ->set('file', $upload)
            ->call('preview')
            ->assertHasNoErrors()
            ->assertSet('summary.total', 2);
        foreach ([0, 1] as $index) {
            $import->call('updateQuestionMapping', $index, 'cp', [$mapping['cp']->id])->assertHasNoErrors();
            $import->call('updateQuestionMapping', $index, 'outcome', [$mapping['tp']->id])->assertHasNoErrors();
        }
        $import->call('importQuestions')->assertHasNoErrors();

        $this->assertSame(2, Question::query()->count());
        $this->assertSame(2, QuestionVersion::query()->where('status', 'PUBLISHED')->count());
        foreach (QuestionVersion::query()->where('status', 'PUBLISHED')->get() as $publishedVersion) {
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
        }
        $matchingVersion = QuestionVersion::query()->where('question_type', 'MATCHING')->sole();
        $shortAnswerVersion = QuestionVersion::query()->where('question_type', 'SHORT_ANSWER')->sole();
        $this->assertSame(['Jakarta'], data_get($shortAnswerVersion->metadata, 'accepted_answers'));
        $this->assertSame(4, QuestionOption::query()->where('question_version_id', $matchingVersion->id)->count());
        $this->assertSame(2, QuestionOption::query()->where('question_version_id', $matchingVersion->id)->whereNotNull('option_key')->whereNull('matching_key')->count());
        $this->assertSame(2, QuestionOption::query()->where('question_version_id', $matchingVersion->id)->whereNull('option_key')->whereNotNull('matching_key')->count());

        $taxonomy = $this->createSystemAssessmentTaxonomy();
        $start = now('Asia/Jakarta')->addMinutes(10)->startOfMinute();
        $end = $start->copy()->addHours(2);
        $examTitle = 'Snapshot DOCX Matching Short Answer';

        Livewire::test(ExamManagement::class)
            ->call('openCreateModal')
            ->set('title', $examTitle)
            ->set('selectedAssignmentId', $fixture['assignment']->id)
            ->set('selectedSemesterId', $fixture['semester']->id)
            ->set('activityName', 'Asesmen DOCX Matching dan Isian Singkat')
            ->set('assessmentPurpose', 'Memastikan struktur jawaban DOCX lolos snapshot.')
            ->set('assessmentOrigin', 'INTERNAL')
            ->set('selectedAssessmentFunctionOptionId', $taxonomy['FUNCTION']->id)
            ->set('selectedAssessmentScopeOptionId', $taxonomy['SCOPE']->id)
            ->set('selectedInstrumentTypeOptionId', $taxonomy['INSTRUMENT']->id)
            ->set('selectedDeliveryModeOptionId', $taxonomy['DELIVERY_MODE']->id)
            ->set('selectedCpIds', [])
            ->set('selectedOutcomeIds', [])
            ->set('startAt', $start->format('Y-m-d\TH:i'))
            ->set('endAt', $end->format('Y-m-d\TH:i'))
            ->call('saveExam')
            ->assertHasNoErrors();

        $exam = Exam::query()->where('title', $examTitle)->firstOrFail();
        $snapshots = $exam->snapshots()->orderBy('sequence')->get();
        $this->assertCount(2, $snapshots);
        $this->assertSame(
            ['MATCHING', 'SHORT_ANSWER'],
            $snapshots->map(fn ($snapshot): ?string => data_get($snapshot->metadata, 'question_type'))
                ->sort()
                ->values()
                ->all()
        );
        $matchingSnapshot = $snapshots->first(fn ($snapshot): bool => data_get($snapshot->metadata, 'question_type') === 'MATCHING');
        $this->assertCount(4, $matchingSnapshot->snapshot_options);
        $this->assertSame(
            ['P1', 'P2'],
            collect($matchingSnapshot->snapshot_options)->filter(fn (array $option): bool =>
                !empty($option['option_key']) && empty($option['matching_key'])
            )->pluck('option_key')->values()->all()
        );
        $this->assertSame(
            ['P1', 'P2'],
            collect($matchingSnapshot->snapshot_options)->filter(fn (array $option): bool =>
                empty($option['option_key']) && !empty($option['matching_key'])
            )->pluck('matching_key')->values()->all()
        );
        $shortSnapshot = $snapshots->first(fn ($snapshot): bool => data_get($snapshot->metadata, 'question_type') === 'SHORT_ANSWER');
        $this->assertSame(['Jakarta'], data_get($shortSnapshot->metadata, 'accepted_answers'));
    }

    public function test_docx_repair_accepts_two_decimal_points_and_saves_question_as_draft(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('c', 64);
        $imported = app(DocxQuestionDraftImporter::class)->import(
            [$this->sourceRow()],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(1, $imported['needs_repair']);
        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', DB::table('question_docx_import_batches')
                ->where('tenant_id', $fixture['tenant']->id)
                ->where('file_sha256', $sourceHash)
                ->value('id'))
            ->sole();

        $changes = $this->repairChanges();
        $changes['default_points'] = 2.86;

        Livewire::test(QuestionDocxImportRepair::class)
            ->call('editItem', (string) $item->id)
            ->assertSee('step="0.01"', false)
            ->assertSet('editingItemId', (string) $item->id)
            ->set('form', $changes)
            ->call('saveRepair')
            ->assertHasNoErrors()
            ->assertSet('editingItemId', null);

        $repairedItem = DB::table('question_docx_import_items')->where('id', $item->id)->sole();
        $this->assertSame('DRAFT_BY_CHOICE', $repairedItem->state);
        $this->assertNotNull($repairedItem->question_id);

        $version = QuestionVersion::query()
            ->where('question_id', (string) $repairedItem->question_id)
            ->where('is_current', true)
            ->sole();

        $this->assertSame('DRAFT', $version->status);
        $this->assertEquals(2.86, (float) $version->default_points);
    }

    public function test_repaired_docx_question_is_published_and_automatically_included_in_exam_snapshot(): void
    {
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('d', 64);
        $imported = app(DocxQuestionDraftImporter::class)->import(
            [$this->sourceRow()],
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
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('file_sha256', $sourceHash)
            ->sole();
        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', $batch->id)
            ->sole();
        $sourcePayload = (string) $item->source_payload;

        $this->assertSame('NEEDS_REPAIR', $item->state);
        $this->assertNull($item->question_id);

        $repair = app(DocxQuestionDraftImporter::class)->repairItem(
            (string) $item->id,
            $this->repairChanges()
        );

        $questionId = (string) $repair['question_id'];
        $this->assertSame('DRAFT_BY_CHOICE', $repair['state']);
        $this->assertSame(1, Question::query()->count());

        $version = QuestionVersion::query()
            ->where('question_id', $questionId)
            ->where('is_current', true)
            ->sole();

        $itemAfterRepair = DB::table('question_docx_import_items')->where('id', $item->id)->sole();
        $this->assertSame($sourcePayload, (string) $itemAfterRepair->source_payload);
        $this->assertSame('DRAFT_BY_CHOICE', $itemAfterRepair->state);
        $this->assertSame($questionId, (string) $itemAfterRepair->question_id);
        $this->assertSame((string) $batch->id, (string) data_get($version->metadata, 'docx_import.batch_id'));
        $this->assertSame($sourceHash, data_get($version->metadata, 'source_file_sha256'));
        $this->assertSame((string) $fixture['assignment']->id, data_get($version->metadata, 'curriculum_mapping.teacher_subject_assignment_id'));

        $bank = Livewire::test(QuestionBank::class)
            ->call('openEditModal', $questionId)
            ->assertHasNoErrors();
        $bank->call('publishQuestion', $questionId, false)
            ->assertHasNoErrors();

        $version->refresh();
        $this->assertSame('PUBLISHED', $version->status);
        $this->assertSame('PUBLISHED_READY', data_get($version->metadata, 'docx_import.state'));

        $itemAfterPublish = DB::table('question_docx_import_items')->where('id', $item->id)->sole();
        $this->assertSame('PUBLISHED_READY', $itemAfterPublish->state);
        $this->assertSame($sourcePayload, (string) $itemAfterPublish->source_payload);

        $taxonomy = $this->createSystemAssessmentTaxonomy();
        $start = now('Asia/Jakarta')->addMinutes(10)->startOfMinute();
        $end = $start->copy()->addHours(2);
        $examTitle = 'Snapshot DOCX Repair Integration';

        Livewire::test(ExamManagement::class)
            ->call('openCreateModal')
            ->set('title', $examTitle)
            ->set('selectedAssignmentId', $fixture['assignment']->id)
            ->set('selectedSemesterId', $fixture['semester']->id)
            ->set('activityName', 'Asesmen dari hasil perbaikan DOCX')
            ->set('assessmentPurpose', 'Memastikan hasil repair masuk snapshot secara otomatis.')
            ->set('assessmentOrigin', 'INTERNAL')
            ->set('selectedAssessmentFunctionOptionId', $taxonomy['FUNCTION']->id)
            ->set('selectedAssessmentScopeOptionId', $taxonomy['SCOPE']->id)
            ->set('selectedInstrumentTypeOptionId', $taxonomy['INSTRUMENT']->id)
            ->set('selectedDeliveryModeOptionId', $taxonomy['DELIVERY_MODE']->id)
            ->set('selectedCpIds', [])
            ->set('selectedOutcomeIds', [])
            ->set('startAt', $start->format('Y-m-d\TH:i'))
            ->set('endAt', $end->format('Y-m-d\TH:i'))
            ->call('saveExam')
            ->assertHasNoErrors()
            ->assertSet('previewQuestionCount', 1)
            ->assertSet('canPreviewCurrentExam', true)
            ->assertDispatched('notify');

        $exam = Exam::query()->where('title', $examTitle)->firstOrFail();
        $this->assertSame('DRAFT', $exam->status);
        $this->assertSame(1, $exam->snapshots()->count());

        $snapshot = $exam->snapshots()->sole();
        $this->assertSame($questionId, (string) $snapshot->source_question_id);
        $this->assertSame((string) $version->id, (string) $snapshot->source_question_version_id);
        $this->assertSame('Berapakah hasil 2 + 2?', $snapshot->snapshot_stem);
        $this->assertSame(100.0, (float) $snapshot->points);
        $this->assertSame($sourceHash, data_get($snapshot->metadata, 'source_file_sha256'));
        $this->assertSame((string) $batch->id, (string) data_get($snapshot->metadata, 'docx_import.batch_id'));
        $this->assertSame('PUBLISHED_READY', data_get($snapshot->metadata, 'docx_import.state'));

        $this->assertSame(1, DB::table('question_docx_import_batches')->where('tenant_id', $fixture['tenant']->id)->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('tenant_id', $fixture['tenant']->id)->count());
        $this->assertSame(1, Question::query()->whereKey($questionId)->count());
    }

    public function test_two_simultaneous_repairs_of_one_docx_ledger_item_materialize_exactly_one_question(): void
    {
        $this->requireMySql8();
        $this->assertTrue(function_exists('pcntl_fork'), 'The MySQL concurrency test requires pcntl_fork in the CI PHP runtime.');

        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('e', 64);
        $imported = app(DocxQuestionDraftImporter::class)->import(
            [$this->sourceRow()],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );
        $this->assertSame(1, $imported['needs_repair']);

        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', DB::table('question_docx_import_batches')
                ->where('tenant_id', $fixture['tenant']->id)
                ->where('file_sha256', $sourceHash)
                ->value('id'))
            ->sole();

        $itemId = (string) $item->id;
        $tenantId = (string) $fixture['tenant']->id;
        $userId = (string) $fixture['user']->id;
        $changes = $this->repairChanges();

        $prefix = sys_get_temp_dir() . '/cbt-docx-repair-' . Str::uuid();
        $startFile = $prefix . '.start';
        $readyFiles = [$prefix . '.ready-a', $prefix . '.ready-b'];
        $attemptingFiles = [$prefix . '.attempting-a', $prefix . '.attempting-b'];
        $resultFiles = [$prefix . '.result-a', $prefix . '.result-b'];
        $pids = [];
        $lockHeld = false;
        $connection = DB::connection();

        try {
            // Commit the RefreshDatabase fixture so forked processes can see it.
            if ($connection->transactionLevel() > 0) {
                $connection->commit();
            }

            // Fork before opening the parent lock transaction. Each child discards
            // its inherited PDO socket and establishes an independent MySQL session.
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('Unable to fork a concurrent DOCX repair worker.');
                }

                if ($pid === 0) {
                    try {
                        DB::purge();
                        DB::reconnect();
                        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');

                        $context = new TenantContext();
                        $context->setTenantId($tenantId);
                        app()->instance(TenantContext::class, $context);

                        Auth::forgetGuards();
                        Auth::shouldUse('web');
                        Auth::guard('web')->setUser(User::query()->findOrFail($userId));

                        file_put_contents($readyFiles[$index], 'ready');
                        $deadline = microtime(true) + 15;
                        while (!is_file($startFile) && microtime(true) < $deadline) {
                            usleep(10000);
                        }
                        if (!is_file($startFile)) {
                            throw new \RuntimeException('Concurrency barrier timed out.');
                        }

                        file_put_contents($attemptingFiles[$index], 'attempting');
                        $result = app(DocxQuestionDraftImporter::class)->repairItem($itemId, $changes);
                        file_put_contents($resultFiles[$index], json_encode([
                            'outcome' => 'success',
                            'question_id' => (string) $result['question_id'],
                            'state' => $result['state'],
                        ], JSON_THROW_ON_ERROR));
                        exit(0);
                    } catch (HttpException $exception) {
                        file_put_contents($resultFiles[$index], json_encode([
                            'outcome' => 'http_error',
                            'status' => $exception->getStatusCode(),
                        ], JSON_THROW_ON_ERROR));
                        exit(0);
                    } catch (Throwable $exception) {
                        file_put_contents($resultFiles[$index], json_encode([
                            'outcome' => 'error',
                            'class' => $exception::class,
                            'message' => $exception->getMessage(),
                        ], JSON_THROW_ON_ERROR));
                        exit(1);
                    }
                }

                $pids[] = $pid;
            }

            $readyDeadline = microtime(true) + 10;
            while ((!is_file($readyFiles[0]) || !is_file($readyFiles[1])) && microtime(true) < $readyDeadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFiles[0], 'First repair worker did not reach the concurrency barrier.');
            $this->assertFileExists($readyFiles[1], 'Second repair worker did not reach the concurrency barrier.');

            // Children may have closed the inherited connection. Reconnect in the
            // parent only after both independent worker sessions are ready.
            DB::purge();
            DB::reconnect();
            $connection = DB::connection();
            $connection->beginTransaction();
            $connection->table('question_docx_import_items')
                ->where('tenant_id', $tenantId)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();
            $lockHeld = true;

            file_put_contents($startFile, 'go');

            // Both independent workers announce immediately before entering repairItem().
            // The parent still owns the ledger row lock; neither request may complete yet.
            $attemptDeadline = microtime(true) + 10;
            while ((!is_file($attemptingFiles[0]) || !is_file($attemptingFiles[1])) && microtime(true) < $attemptDeadline) {
                usleep(10000);
            }
            $this->assertFileExists($attemptingFiles[0], 'First worker did not enter the repair call.');
            $this->assertFileExists($attemptingFiles[1], 'Second worker did not enter the repair call.');

            usleep(500000);
            $this->assertFileDoesNotExist($resultFiles[0], 'First repair completed while the parent held the ledger row lock.');
            $this->assertFileDoesNotExist($resultFiles[1], 'Second repair completed while the parent held the ledger row lock.');
            foreach ($pids as $pid) {
                $status = 0;
                $this->assertSame(
                    0,
                    pcntl_waitpid($pid, $status, WNOHANG),
                    'A repair worker exited before the parent released the ledger row lock.'
                );
            }

            $connection->commit();
            $lockHeld = false;

            foreach ($pids as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status), 'A repair worker did not exit normally.');
                $this->assertSame(0, pcntl_wexitstatus($status), 'A repair worker reported an unexpected exception.');
            }

            $results = array_map(
                fn (string $file): array => json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR),
                $resultFiles
            );

            $successes = array_values(array_filter($results, fn (array $result): bool => ($result['outcome'] ?? null) === 'success'));
            $conflicts = array_values(array_filter($results, fn (array $result): bool => ($result['outcome'] ?? null) === 'http_error' && (int) ($result['status'] ?? 0) === 409));

            $this->assertCount(1, $successes, 'Exactly one concurrent repair may materialize the source ledger item.');
            $this->assertCount(1, $conflicts, 'The losing repair must observe the committed question_id and fail with HTTP 409.');

            $itemAfter = DB::table('question_docx_import_items')->where('id', $itemId)->sole();
            $this->assertNotNull($itemAfter->question_id);
            $this->assertSame('DRAFT_BY_CHOICE', $itemAfter->state);
            $this->assertSame((string) $item->source_payload, (string) $itemAfter->source_payload);
            $this->assertNotNull($itemAfter->repaired_payload);
            $this->assertSame(1, Question::query()->count());
            $this->assertSame(1, DB::table('question_docx_import_batches')->count());
            $this->assertSame(1, DB::table('question_docx_import_items')->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'QUESTION_DOCX_ITEM_REPAIRED')->count());
        } finally {
            if ($lockHeld && $connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            if (!is_file($startFile)) {
                @file_put_contents($startFile, 'go');
            }
            foreach ($pids as $pid) {
                $status = 0;
                $waited = pcntl_waitpid($pid, $status, WNOHANG);
                if ($waited === 0) {
                    pcntl_waitpid($pid, $status);
                }
            }
            foreach (array_merge([$startFile], $readyFiles, $attemptingFiles, $resultFiles) as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            // The fixture was committed for cross-process visibility. Force the next
            // RefreshDatabase test to rebuild the disposable CI schema from migrations.
            RefreshDatabaseState::$migrated = false;
        }
    }

    private function createRawDocx(array $paragraphXml): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbt-docx-batch-');
        if ($path === false) {
            $this->fail('Unable to allocate a temporary DOCX path.');
        }
        @unlink($path);
        $path .= '.docx';

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . implode('', $paragraphXml) . '<w:sectPr/></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
        $relationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Unable to create temporary DOCX package.');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $relationships);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        $this->temporaryFiles[] = $path;
        return $path;
    }

    private function sourceRow(): array
    {
        return [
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
    }

    private function repairChanges(): array
    {
        return [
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
        ];
    }


    /**
     * Synthetic checksum-verified provenance used only by this integration test.
     * It is deliberately marked as a fixture, never as a government artifact.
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
            'assignment_id' => (string) $assignment->id,
            'purpose' => 'DOCX repair and exam snapshot integration test',
        ], JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $payload);
        $source = \App\Models\CurriculumReferenceSource::create([
            'tenant_id' => $tenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'DOCX-REPAIR-' . $fixtureKey,
            'title' => 'Synthetic checksum-verified DOCX test fixture',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:docx-repair:' . $fixtureKey,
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
            'version_code' => 'DOCX-REPAIR-' . $fixtureKey,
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
            'description' => 'Assignment-bound TP for DOCX integration test',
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
            'description' => 'Assignment-bound ATP for DOCX integration test',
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
        $questionPermission = Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $viewPermission = Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $examPermission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $role->permissions()->attach([$questionPermission->id, $viewPermission->id, $examPermission->id]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji DOCX Repair Snapshot',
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
            'name' => 'V-A-DOCX-REPAIR',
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

        return compact('tenant', 'user', 'role', 'questionPermission', 'examPermission', 'profile', 'curriculum', 'phase', 'grade', 'year', 'semester', 'subject', 'rombel', 'assignment');
    }

    private function createSystemAssessmentTaxonomy(): array
    {
        $systemTenant = Tenant::query()->find(Tenant::SYSTEM_TENANT_ID);
        if (!$systemTenant) {
            $systemTenant = Tenant::create([
                'id' => Tenant::SYSTEM_TENANT_ID,
                'name' => 'System Global',
                'code' => Tenant::SYSTEM_TENANT_CODE,
            ]);
        }

        $taxonomy = [];
        foreach ([
            ['FUNCTION', 'SUMATIF', 'Asesmen Sumatif'],
            ['SCOPE', 'LINGKUP_MATERI', 'Sumatif Lingkup Materi'],
            ['INSTRUMENT', 'TES_TERTULIS', 'Tes Tertulis'],
            ['DELIVERY_MODE', 'CBT', 'CBT'],
        ] as [$dimension, $code, $label]) {
            $taxonomy[$dimension] = AssessmentTaxonomyOption::create([
                'tenant_id' => $systemTenant->id,
                'dimension' => $dimension,
                'code' => $code,
                'label' => $label,
                'version_code' => 'DOCX-REPAIR-TEST-1',
                'status' => 'ACTIVE',
                'is_selectable' => true,
                'is_official' => true,
                'is_editable' => false,
                'sort_order' => 1,
            ]);
        }

        return $taxonomy;
    }

    private function requireMySql8(): void
    {
        $this->assertSame('mysql', DB::getDriverName(), 'DOCX ledger concurrency tests require MySQL 8.');
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsString('8.', $version);
    }
}
