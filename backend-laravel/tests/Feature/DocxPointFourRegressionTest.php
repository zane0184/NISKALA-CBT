<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Questions\DocxQuestionDraftImporter;
use App\Services\Questions\DocxQuestionParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class DocxPointFourRegressionTest extends TestCase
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

    public function test_real_docx_binary_is_parsed_imported_and_retained_in_the_ledger(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $path = $this->createDocxBinary([
            '1. [PG] Berapakah hasil 2 + 2?',
            'A. Empat',
            'B. Lima',
            'KUNCI: A',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(1, $parsed['total']);
        $this->assertCount(1, $parsed['questions']);

        $sourceRow = $parsed['questions'][0];
        $this->assertSame('Berapakah hasil 2 + 2?', $sourceRow['stem']);
        $this->assertSame('A', data_get($sourceRow, 'source_answer_key.text'));

        // Model the explicit teacher confirmation made in the import preview;
        // source locator and OOXML evidence still come from the parsed binary.
        $sourceRow['answer_key_confirmed'] = true;
        foreach ($sourceRow['options'] as &$option) {
            $option['is_correct'] = strtoupper((string) $option['option_key']) === 'A';
        }
        unset($option);
        $sourceRow['source_review_required'] = false;
        $sourceRow['source_review_reasons'] = [];
        $sourceRow['import_action'] = 'DRAFT';
        $sourceRow['included'] = true;

        $sourceHash = hash_file('sha256', $path);
        $result = app(DocxQuestionDraftImporter::class)->import(
            [$sourceRow],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            $path,
            []
        );

        $this->assertSame(1, $result['imported']);
        $this->assertSame(1, $result['question_count']);
        $this->assertSame(1, $result['draft']);
        $this->assertSame(0, $result['published']);
        $this->assertSame(0, $result['needs_repair']);

        $batch = DB::table('question_docx_import_batches')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('file_sha256', $sourceHash)
            ->sole();
        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', $batch->id)
            ->sole();
        $payload = json_decode((string) $item->source_payload, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, (int) $batch->imported_count);
        $this->assertSame('DRAFT_BY_CHOICE', $item->state);
        $this->assertNotNull($item->question_id);
        $this->assertSame('Berapakah hasil 2 + 2?', $payload['stem']);
        $this->assertSame('A', data_get($payload, 'source_answer_key.text'));
        $this->assertSame($sourceHash, $result['batch_sha256']);
        $this->assertSame(1, Question::query()->count());
        $this->assertSame(1, DB::table('question_docx_import_items')->where('batch_id', $batch->id)->count());
    }

    public function test_repair_is_denied_without_question_manage_permission_and_ledger_is_unchanged(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('f', 64);
        $result = app(DocxQuestionDraftImporter::class)->import(
            [$this->invalidSourceRow(1)],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );
        $this->assertSame(1, $result['needs_repair']);

        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', DB::table('question_docx_import_batches')
                ->where('tenant_id', $fixture['tenant']->id)
                ->where('file_sha256', $sourceHash)
                ->value('id'))
            ->sole();
        $originalPayload = (string) $item->source_payload;

        $fixture['role']->permissions()->detach($fixture['questionPermission']->id);

        try {
            app(DocxQuestionDraftImporter::class)->repairItem((string) $item->id, $this->repairChanges());
            $this->fail('A Guru without question.manage must not repair a DOCX ledger item.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $itemAfter = DB::table('question_docx_import_items')->where('id', $item->id)->sole();
        $this->assertSame($originalPayload, (string) $itemAfter->source_payload);
        $this->assertSame('NEEDS_REPAIR', $itemAfter->state);
        $this->assertNull($itemAfter->question_id);
        $this->assertNull($itemAfter->repaired_payload);
        $this->assertSame(0, Question::query()->count());
    }

    public function test_repair_is_denied_when_source_assignment_is_not_owned_by_the_current_guru(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $sourceHash = str_repeat('g', 64);
        $result = app(DocxQuestionDraftImporter::class)->import(
            [$this->invalidSourceRow(1)],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );
        $this->assertSame(1, $result['needs_repair']);

        $batchId = DB::table('question_docx_import_batches')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('file_sha256', $sourceHash)
            ->value('id');
        $item = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', $batchId)
            ->sole();
        $originalPayload = (string) $item->source_payload;

        $otherUser = User::factory()->create(['is_active' => true]);
        $otherProfile = TeacherProfile::create([
            'user_id' => $otherUser->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010202900002',
            'employee_identifier' => '3174010202900002',
            'full_name' => 'Guru Pemilik Penugasan Baru',
        ]);
        $fixture['assignment']->forceFill(['teacher_profile_id' => $otherProfile->id])->save();

        try {
            app(DocxQuestionDraftImporter::class)->repairItem((string) $item->id, $this->repairChanges());
            $this->fail('A Guru must not repair an item from an assignment no longer owned by that Guru.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $itemAfter = DB::table('question_docx_import_items')->where('id', $item->id)->sole();
        $this->assertSame($originalPayload, (string) $itemAfter->source_payload);
        $this->assertSame('NEEDS_REPAIR', $itemAfter->state);
        $this->assertNull($itemAfter->question_id);
        $this->assertNull($itemAfter->repaired_payload);
        $this->assertSame(0, Question::query()->count());
    }

    public function test_ledger_aggregate_counters_match_persisted_batch_and_item_states(): void
    {
        $this->requireMySql8();
        $fixture = $this->createGuruAssignment();
        $this->actingAs($fixture['user']);

        $valid = $this->validSourceRow(5);
        $duplicateInvalid = $this->invalidSourceRow(5, 2);
        $missingSequenceInvalid = $this->invalidSourceRow(null, 3);

        $sourceHash = str_repeat('h', 64);
        $result = app(DocxQuestionDraftImporter::class)->import(
            [$valid, $duplicateInvalid, $missingSequenceInvalid],
            $sourceHash,
            (string) $fixture['assignment']->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $batch = DB::table('question_docx_import_batches')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('file_sha256', $sourceHash)
            ->sole();
        $items = DB::table('question_docx_import_items')
            ->where('tenant_id', $fixture['tenant']->id)
            ->where('batch_id', $batch->id)
            ->get();

        $stateCounts = $items->countBy('state');
        $questionItemCount = $items->whereNotNull('question_id')->count();

        $this->assertSame(3, $result['imported']);
        $this->assertSame(1, $result['question_count']);
        $this->assertSame(1, $result['draft']);
        $this->assertSame(0, $result['published']);
        $this->assertSame(2, $result['needs_repair']);
        $this->assertSame(3, (int) $batch->imported_count);
        $this->assertSame($result['imported'], $items->count());
        $this->assertSame($result['question_count'], $questionItemCount);
        $this->assertSame($result['draft'], $stateCounts->get('DRAFT_BY_CHOICE', 0));
        $this->assertSame($result['published'], $stateCounts->get('PUBLISHED_READY', 0));
        $this->assertSame($result['needs_repair'], $stateCounts->get('NEEDS_REPAIR', 0));
        $this->assertSame([5, 6, 7], $items->pluck('source_sequence')->sort()->values()->map(fn ($value): int => (int) $value)->all());
        $this->assertSame(1, Question::query()->count());
    }

    private function validSourceRow(int $sequence): array
    {
        return [
            'source_number' => 1,
            'source_locator' => ['sequence' => $sequence, 'kind' => 'paragraph', 'block_index' => 1],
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
    }

    private function invalidSourceRow(?int $sequence, int $sourceNumber = 1): array
    {
        $locator = ['kind' => 'paragraph', 'block_index' => $sourceNumber];
        if ($sequence !== null) {
            $locator['sequence'] = $sequence;
        }

        return [
            'source_number' => $sourceNumber,
            'source_locator' => $locator,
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
        $role->permissions()->attach([$questionPermission->id, $viewPermission->id]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji PR17 Point 4',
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
            'name' => 'V-A-DOCX-POINT4',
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

        return compact('tenant', 'user', 'role', 'questionPermission', 'viewPermission', 'profile', 'assignment');
    }

    private function createDocxBinary(array $paragraphs): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbt-docx-point4-');
        if ($path === false) {
            $this->fail('Unable to allocate a temporary DOCX path.');
        }

        @unlink($path);
        $path .= '.docx';
        $this->temporaryFiles[] = $path;

        $paragraphXml = '';
        foreach ($paragraphs as $text) {
            $paragraphXml .= '<w:p><w:r><w:t xml:space="preserve">'
                . htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</w:t></w:r></w:p>';
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . $paragraphXml . '<w:sectPr/></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
        $rootRelationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Unable to create the temporary DOCX package.');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRelationships);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        return $path;
    }

    private function requireMySql8(): void
    {
        $this->assertSame('mysql', DB::getDriverName(), 'DOCX point-4 regression tests require MySQL 8.');
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsString('8.', $version);
    }
}
