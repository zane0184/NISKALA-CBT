<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\QuestionBank;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\Rombel;
use App\Models\Role;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QuestionBankLivewireActionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_teacher_can_edit_copy_archive_and_receive_publication_warning_through_livewire(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $teacher = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permissions = collect([
            ['question.view', 'Lihat Bank Soal'],
            ['question.manage', 'Kelola Bank Soal'],
        ])->map(fn (array $permission) => Permission::create([
            'name' => $permission[0],
            'label' => $permission[1],
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());
        $teacher->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900091',
            'employee_identifier' => '3174010101900091',
            'full_name' => 'Guru Uji Aksi Bank Soal',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'name' => 'Kelas 4',
            'level' => 4,
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $sourceRombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-A',
        ]);
        $targetRombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-B',
        ]);

        $makeAssignment = function (Rombel $rombel) use ($profile, $subject, $year, $semester, $teacher): TeacherSubjectAssignment {
            return TeacherSubjectAssignment::create([
                'teacher_profile_id' => $profile->id,
                'subject_id' => $subject->id,
                'rombel_id' => $rombel->id,
                'academic_year_id' => $year->id,
                'semester_id' => $semester->id,
                'status' => 'ACTIVE',
                'starts_at' => now()->subDay()->toDateString(),
                'ends_at' => now()->addMonth()->toDateString(),
                'created_by' => $teacher->id,
                'tenant_curriculum_registration_id' => null,
                'multi_curriculum_version_id' => null,
                'curriculum_owner_id' => null,
            ]);
        };
        $sourceAssignment = $makeAssignment($sourceRombel);
        $targetAssignment = $makeAssignment($targetRombel);

        $source = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'LIVEWIRE-ACTION-SOURCE',
            'status' => 'DRAFT',
            'visibility' => 'PRIVATE',
            'curriculum_id' => $curriculum->id,
            'subject_id' => $subject->id,
            'phase_id' => $phase->id,
            'grade_level_id' => $grade->id,
            'created_by' => $teacher->id,
            'updated_by' => $teacher->id,
        ]);
        $sourceVersion = QuestionVersion::create([
            'question_id' => $source->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 2 + 2?',
            'default_points' => 2,
            'metadata' => [
                'curriculum_mapping' => ['teacher_subject_assignment_id' => $sourceAssignment->id],
            ],
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $teacher->id,
        ]);
        foreach ([['A', 'Empat', true], ['B', 'Lima', false]] as $index => [$key, $answer, $correct]) {
            QuestionOption::create([
                'question_version_id' => $sourceVersion->id,
                'option_key' => $key,
                'content' => $answer,
                'is_correct' => $correct,
                'sequence' => $index + 1,
                'score_weight' => $correct ? 1 : 0,
            ]);
        }

        $draftForPublication = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'LIVEWIRE-PUBLISH-WARNING',
            'status' => 'DRAFT',
            'visibility' => 'PRIVATE',
            'subject_id' => $subject->id,
            'phase_id' => $phase->id,
            'grade_level_id' => $grade->id,
            'created_by' => $teacher->id,
            'updated_by' => $teacher->id,
        ]);
        QuestionVersion::create([
            'question_id' => $draftForPublication->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'ESSAY',
            'stem' => 'Jelaskan hasil penjumlahan.',
            'explanation' => '',
            'default_points' => 2,
            'metadata' => [],
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $teacher->id,
        ]);

        $this->actingAs($teacher);
        $questionCountBeforeCopy = Question::query()->count();

        $component = Livewire::test(QuestionBank::class)
            ->call('openEditModal', $source->id)
            ->assertSet('showModal', true)
            ->assertSet('editingQuestionId', $source->id)
            ->call('copyQuestion', $source->id)
            ->assertSet('showCopyModal', true)
            ->set('copyTargetAcademicYearId', $year->id)
            ->set('copyTargetSemesterId', $semester->id)
            ->set('copyTargetAssignmentId', $targetAssignment->id)
            ->call('confirmCopyQuestion')
            ->assertHasNoErrors()
            ->assertSet('showCopyModal', false);

        $this->assertSame($questionCountBeforeCopy + 1, Question::query()->count());
        $this->assertDatabaseHas('questions', [
            'question_code' => 'LIVEWIRE-ACTION-SOURCE',
            'status' => 'DRAFT',
        ]);
        $this->assertDatabaseHas('questions', [
            'subject_id' => $subject->id,
            'status' => 'DRAFT',
        ]);

        $component->call('confirmDeleteQuestion', $source->id)
            ->assertSet('showDeleteModal', true)
            ->call('deleteQuestion')
            ->assertSet('showDeleteModal', false);

        $this->assertSame('ARCHIVED', $source->fresh()->status);
        $this->assertSoftDeleted('questions', ['id' => $source->id]);

        $component->call('publishQuestion', $draftForPublication->id)
            ->assertHasNoErrors()
            ->assertSee('Soal belum dapat dipublikasikan')
            ->assertSee('pedoman penskoran/rubrik');

        $this->assertSame('DRAFT', $draftForPublication->fresh()->status);
    }

    public function test_teacher_question_bank_cards_deduplicate_media_and_clean_stem_artifacts(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('question-bank-stem-content img', $view);
        $this->assertStringContainsString('flex-direction: column', $view);
        $this->assertStringContainsString('align-items: flex-start', $view);
        $this->assertStringContainsString('gap: .375rem', $view);
        $this->assertStringContainsString('rounded-xl border border-slate-200 bg-slate-50/70 p-4 flex flex-col items-start text-left gap-2', $view);
        $this->assertStringContainsString('dir="ltr"', $view);
        $this->assertStringContainsString('text-align: left !important', $view);
        $this->assertStringContainsString('align-self: stretch !important', $view);
        $this->assertStringContainsString('justify-content: flex-start !important', $view);
        $this->assertStringContainsString('max-height: 220px', $view);
        $this->assertStringContainsString('display: flex !important; flex-direction: column !important; align-items: flex-start !important; text-align: left !important;', $view);
        $this->assertStringContainsString('question-bank-stem-text', $view);
        $this->assertStringContainsString('whitespace-pre-wrap', $view);
        $this->assertStringContainsString('stimulus_media', $view);
        $this->assertStringContainsString('media_assets', $view);
        $this->assertStringContainsString('docx_blocks', $view);
        $this->assertStringContainsString('max-height: 220px', $view);
        $this->assertStringContainsString('question-bank-source-preview', $view);
        $this->assertStringContainsString('display: block !important', $view);
        $this->assertStringContainsString('[.)=:]', $view);
        $this->assertStringContainsString('standaloneQuestionMedia as $media', $view);
        $this->assertStringNotContainsString('flex flex-wrap gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3', $view);
        $this->assertStringContainsString('question-bank-option-content img', $view);
        $componentView = file_get_contents(resource_path('views/components/questions/docx-render-blocks.blade.php'));
        $this->assertStringContainsString('KUNCI', $componentView);
        $this->assertStringContainsString('dir="ltr"', $componentView);
        $this->assertStringContainsString('text-align: left !important', $componentView);
        $this->assertStringContainsString('align-self: stretch !important', $componentView);
        $this->assertStringContainsString('justify-content: flex-start !important', $componentView);
        $this->assertStringContainsString("preg_replace('/\\\\R{2,}/u'", $componentView);
        $this->assertStringContainsString('SOAL', $componentView);
        $this->assertStringContainsString('margin: .25rem 0', $componentView);
        $this->assertStringContainsString('max-height: 150px', $view);
        $this->assertStringContainsString('$stemImageIds', $view);
        $this->assertStringContainsString('$standaloneQuestionMedia', $view);
        $this->assertStringContainsString("->where('type', 'image')->pluck('media_id')", $view);
        $this->assertStringContainsString("media_asset_ids", $view);
        $this->assertStringContainsString("SOAL\\\\s+\\\\d+", $view);
        $this->assertStringContainsString("KUNCI\\\\s*:", $view);
        $this->assertStringContainsString("(?:\\\\[[^\\\\]]+\\\\]|\\\\([^)]*\\\\))", $view);
        $this->assertStringContainsString('$displayStemText', $view);
        $this->assertStringContainsString('@foreach($stemInlineBlocks as $stemBlock)', $view);
        $this->assertStringContainsString("=== 'image'", $view);
        $this->assertStringContainsString('question-bank-stem-content', $view);
        $this->assertStringContainsString('question-bank-option-content min-w-0', $view);
        $this->assertStringContainsString('$cleanOptionText', $view);
        $this->assertStringContainsString('[A-Ea-e]', $view);
        $this->assertStringContainsString('flex items-start gap-2', $view);

        $parser = file_get_contents(app_path('Services/Questions/DocxQuestionParser.php'));
        $this->assertIsString($parser);
        $this->assertStringContainsString('$isManualStatementNumber', $parser);
        $this->assertStringContainsString('$numberedQuestionTypeHint', $parser);
        $this->assertStringContainsString('$isAutomaticStatementNumber', $parser);
        $this->assertStringContainsString('statementPrefix', $parser);
        $this->assertStringContainsString('.//c:chart/@r:id', $parser);
    }

    public function test_teacher_bank_soal_http_route_renders_docx_image_cards_as_a_single_vertical_column(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $teacher = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permissions = collect([
            ['question.view', 'Lihat Bank Soal'],
            ['question.manage', 'Kelola Bank Soal'],
        ])->map(fn (array $permission) => Permission::create([
            'name' => $permission[0],
            'label' => $permission[1],
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());
        $teacher->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900092',
            'employee_identifier' => '3174010101900092',
            'full_name' => 'Guru Uji Kartu Bergambar',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'name' => 'Kelas 4',
            'level' => 4,
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'IPAS']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-A',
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
            'created_by' => $teacher->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        foreach (['DRAFT', 'PUBLISHED'] as $status) {
            $question = Question::create([
                'owner_type' => 'SUBJECT',
                'question_code' => 'HTTP-IMAGE-' . $status,
                'status' => $status,
                'visibility' => 'PRIVATE',
                'curriculum_id' => $curriculum->id,
                'subject_id' => $subject->id,
                'phase_id' => $phase->id,
                'grade_level_id' => $grade->id,
                'created_by' => $teacher->id,
                'updated_by' => $teacher->id,
            ]);
            QuestionVersion::create([
                'question_id' => $question->id,
                'major_version' => 1,
                'minor_version' => 0,
                'question_type' => 'MULTIPLE_CHOICE',
                'stem' => '<table><tr><td style="text-align:right">SOAL 17. [PG] Perhatikan gambar berikut!</td><td><img data-media-id="11111111-1111-4111-8111-111111111117" alt="Ilustrasi soal"></td></tr><tr><td>yang ditunjukkan oleh huruf d pada</td><td>Proses pernafasan yang terjadi pada organ gambar tersebut adalah.... KUNCI: A</td></tr></table>',
                'default_points' => 1,
                'metadata' => [
                    'curriculum_mapping' => ['teacher_subject_assignment_id' => $assignment->id],
                    'rich_content' => [
                        'inline_content_blocks' => [[
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>SOAL 2. [PG] Perhatikan gambar berikut!</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>1) Pernyataan pertama</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>2) Pernyataan kedua</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>3) Pernyataan ketiga</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:drawing><c:chart r:id="rIdChart"/></w:drawing><w:t>yang ditunjukkan oleh huruf d pada</w:t></w:r></w:p>',
                            'inline_media' => [[
                                'relationship_id' => 'rIdChart',
                                'media_asset_id' => '11111111-1111-4111-8111-111111111117',
                            ]],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>Proses pernafasan yang terjadi pada organ</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>gambar tersebut adalah.... KUNCI: A</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ], [
                            'type' => 'DOCX_PARAGRAPH',
                            'source_xml' => '<w:p><w:r><w:t>A. penyaringan udara secara kasar</w:t></w:r></w:p>',
                            'inline_media' => [],
                        ]],
                    ],
                ],
                'status' => $status,
                'is_current' => true,
                'created_by' => $teacher->id,
            ]);
            QuestionOption::create([
                'question_version_id' => QuestionVersion::query()->where('question_id', $question->id)->value('id'),
                'option_key' => 'A',
                'content' => 'A. penyaringan udara secara kasar',
                'is_correct' => true,
                'sequence' => 1,
                'score_weight' => 1,
            ]);
        }

        $this->actingAs($teacher);
        $response = $this->get('/guru/bank-soal');

        $response->assertOk();
        $response->assertSee('flex-direction: column', false);
        $response->assertSee('dir="ltr"', false);
        $response->assertSee('text-align: left !important', false);
        $response->assertSee('align-self: stretch !important', false);
        $response->assertSee('justify-content: flex-start !important', false);
        $response->assertSee('align-items: flex-start', false);
        $response->assertSee('max-height: 220px', false);
        $response->assertSee('question-bank-stem-text', false);
        $response->assertSee('display: block !important', false);
        $response->assertSee('Perhatikan gambar berikut!', false);
        $response->assertSee('1) Pernyataan pertama', false);
        $response->assertSee('2) Pernyataan kedua', false);
        $response->assertSee('3) Pernyataan ketiga', false);
        $response->assertSee('alt="Gambar soal"', false);
        $response->assertSee('yang ditunjukkan oleh huruf d pada', false);
        $response->assertSee('Proses pernafasan yang terjadi pada organ', false);
        $response->assertSee('gambar tersebut adalah....', false);
        $orderedHtml = $response->getContent();
        $openingTextPosition = strpos($orderedHtml, 'Perhatikan gambar berikut!');
        $inlineImagePosition = strpos($orderedHtml, 'alt="Gambar soal"');
        $continuationTextPosition = strpos($orderedHtml, 'yang ditunjukkan oleh huruf d pada');
        $this->assertNotFalse($openingTextPosition);
        $this->assertNotFalse($inlineImagePosition);
        $this->assertNotFalse($continuationTextPosition);
        $this->assertTrue(
            $openingTextPosition < $inlineImagePosition && $inlineImagePosition < $continuationTextPosition,
            'DOCX stem paragraphs and inline images must remain in their original source order.'
        );
        $response->assertDontSee('<table', false);
        $response->assertSee('gambar tersebut adalah....', false);
        $response->assertDontSee('SOAL 17. [PG]', false);
        $response->assertDontSee('SOAL 2. [PG]', false);
        $response->assertDontSee('KUNCI: A', false);
        $response->assertSee('penyaringan udara secara kasar', false);
        $response->assertDontSee('A. penyaringan udara secara kasar', false);
        $response->assertDontSee('a. penyaringan udara secara kasar', false);
        $this->assertSame(2, substr_count($response->getContent(), 'penyaringan udara secara kasar'), 'Each option must appear once, only in its answer-choice section.');
        $this->assertStringContainsString('gap: .375rem', $response->getContent());
        $this->assertStringContainsString('margin: 0 !important', $response->getContent());
        $this->assertStringContainsString('max-height: 220px', $response->getContent());
        $this->assertStringContainsString('flex-direction: column !important', $response->getContent());
        $this->assertStringContainsString('text-align: left !important', $response->getContent());
        $this->assertSame(2, substr_count($response->getContent(), 'alt="Gambar soal"'));
    }

}
