<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Rombel;
use App\Models\Role;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Models\QuestionVersion;
use App\Services\Questions\CurriculumAutoMappingResolver;
use App\Services\Questions\DocxQuestionDraftImporter;
use Mockery;
use App\Services\Curriculum\IntegratedCurriculumPackageGuard;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntegratedCurriculumPackageGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_verified_integrated_kurmer_kbc_package_is_accepted_and_ambiguity_fails_closed(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tenantId = TenantContext::resolveDefaultTenantId();
        $versionId = MultiCurriculumVersion::query()
            ->where('version_code', 'KMA-1503-2025')
            ->value('id');

        $this->assertNotNull($versionId, 'The verified integrated curriculum package must be seeded.');

        TenantCurriculumRegistration::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'multi_curriculum_version_id' => $versionId,
            ],
            [
                'curriculum_owner_id' => Tenant::SYSTEM_TENANT_ID,
                'status' => 'ACTIVE',
                'registered_at' => now(),
            ]
        );

        $guard = app(IntegratedCurriculumPackageGuard::class);
        $registrations = $guard->activeIntegratedRegistrations($tenantId);

        $this->assertCount(1, $registrations);
        $registration = $registrations->first();
        $this->assertTrue($guard->supportsIntegratedPackage($registration));
        $this->assertSame($registration->id, $guard->resolveUniqueActiveRegistration($tenantId)?->id);

        // A curriculum with a different package identity must be rejected,
        // even when its version and registration are otherwise active.
        $curriculum = $registration->version->curriculum;
        $originalCode = $curriculum->code;
        $curriculum->code = 'UNSUPPORTED_CURRICULUM_PACKAGE';
        $curriculum->save();
        $this->assertFalse($guard->supportsIntegratedPackage($registration));
        $curriculum->code = $originalCode;
        $curriculum->save();

        // A second complete active package is ambiguous: the resolver must
        // return no winner rather than choosing the newest registration.
        $version = $registration->version;
        $secondVersion = $version->replicate();
        $secondVersion->version_code = $version->version_code.'-SECOND';
        $secondVersion->save();

        $requiredTypes = ['PANCA_CINTA', 'PM_PRINCIPLE', 'PM_OLAH', 'PM_FRAMEWORK', 'DIMENSI_PROFIL_LULUSAN'];
        $sourceNodes = MultiCurriculumStructure::query()
            ->where('tenant_id', (string) $registration->curriculum_owner_id)
            ->where('multi_curriculum_version_id', (string) $version->id)
            ->whereIn('node_type', $requiredTypes)
            ->get();

        foreach ($sourceNodes as $sourceNode) {
            $copy = $sourceNode->replicate();
            $copy->multi_curriculum_version_id = $secondVersion->id;
            $copy->save();
        }

        TenantCurriculumRegistration::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $secondVersion->id,
            'curriculum_owner_id' => $registration->curriculum_owner_id,
            'status' => 'ACTIVE',
            'registered_at' => now()->addSecond(),
        ]);

        $this->assertCount(2, $guard->activeIntegratedRegistrations($tenantId));
        $this->assertNull($guard->resolveUniqueActiveRegistration($tenantId));
    }

    public function test_fresh_install_curriculum_seed_is_idempotent_and_keeps_unverified_mulok_unmapped(): void
    {
        $this->seed(DatabaseSeeder::class);

        $snapshot = static fn (): array => [
            'cp' => \Illuminate\Support\Facades\DB::table('multi_learning_outcomes')
                ->where('outcome_type', 'CP')->count(),
            'tenant_outcomes' => \Illuminate\Support\Facades\DB::table('tenant_learning_outcomes')->count(),
            'registrations' => \Illuminate\Support\Facades\DB::table('tenant_curriculum_registrations')->count(),
            'subjects' => \Illuminate\Support\Facades\DB::table('subjects')->count(),
        ];

        $firstSeed = $snapshot();
        $this->assertSame(103, $firstSeed['cp']);
        $this->assertSame(0, $firstSeed['tenant_outcomes']);

        $mulokCpIds = \Illuminate\Support\Facades\DB::table('multi_learning_outcomes')
            ->where('outcome_type', 'CP')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.subject_code')) = ?", ['MUATAN_LOKAL'])
            ->pluck('id');

        // The three MI phases each contain two generic local-content CP
        // elements, but none may be projected into active TP/ATP mappings
        // until the madrasah validates its local content.
        $this->assertCount(6, $mulokCpIds);
        $this->assertSame(
            0,
            \Illuminate\Support\Facades\DB::table('tenant_learning_outcomes')
                ->whereIn('parent_cp_id', $mulokCpIds)
                ->count()
        );

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($firstSeed, $snapshot(), 'Running DatabaseSeeder twice must be idempotent.');
        $this->assertSame(
            0,
            \Illuminate\Support\Facades\DB::table('tenant_learning_outcomes')
                ->whereIn('outcome_type', ['TP', 'ATP'])
                ->count(),
            'The KBC master seeder must not fabricate TP/ATP or mark synthetic outcomes as verified.'
        );
        $this->assertSame(
            0,
            \Illuminate\Support\Facades\DB::table('multi_learning_outcomes as outcomes')
                ->leftJoin('multi_curriculum_structures as structures', 'structures.id', '=', 'outcomes.multi_curriculum_structure_id')
                ->whereNull('structures.id')
                ->count(),
            'Every master learning outcome must retain its actual multi_curriculum_structures relation.'
        );
    }


    public function test_docx_import_persists_mulok_question_version_as_not_mapped_without_partial_relations(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tenantId = TenantContext::resolveDefaultTenantId();
        $tenant = Tenant::query()->whereKey($tenantId)->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($tenantId);
        $this->app->instance(TenantContext::class, $context);

        $teacher = User::factory()->create(['tenant_id' => $tenantId, 'is_active' => true]);
        $role = Role::query()->firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        $permission = Permission::query()->firstOrCreate(['name' => 'question.manage'], ['label' => 'Kelola Bank Soal']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $teacher->roles()->syncWithoutDetaching([$role->id]);

        $profile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900191',
            'employee_identifier' => '3174010101900191',
            'full_name' => 'Guru Uji Muatan Lokal',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'name' => 'Kelas 4',
            'level' => 4,
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::query()->create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::query()->firstOrCreate(
            ['code' => 'MUATAN_LOKAL'],
            ['name' => 'Muatan Lokal']
        );
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'IV-MULOK',
        ]);
        $assignment = TeacherSubjectAssignment::query()->create([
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
            'curriculum_context_snapshot' => ['phase' => ['code' => 'B'], 'grade' => ['level' => 4]],
        ]);

        $resolver = Mockery::mock(CurriculumAutoMappingResolver::class);
        // Empty legacy/general imports must not invoke heuristic resolution.
        // DOCX preview-originated empty mappings carry mapping_pending_teacher
        // and are persisted as PENDING_TEACHER by the importer instead.
        $resolver->shouldNotReceive('resolveValidated');
        $this->app->instance(CurriculumAutoMappingResolver::class, $resolver);

        $this->actingAs($teacher);
        $result = app(DocxQuestionDraftImporter::class)->import(
            [[
                'included' => true,
                'source_number' => 1,
                'source_locator' => ['sequence' => 1],
                'question_type' => 'ESSAY',
                'stem' => 'Soal Muatan Lokal untuk diuji.',
                'difficulty' => 'MEDIUM',
                'options' => [],
                'explanation' => 'Rubrik penilaian telah disediakan untuk pengujian.',
                'default_points' => 10,
                'answer_key_confirmed' => true,
                'import_action' => 'DRAFT',
                'mapping_cp_ids' => [],
                'mapping_outcome_ids' => [],
                'mapping_manual' => false,
                'source_fragments' => [],
                'blocked_features' => [],
                'source_review_required' => false,
                'source_review_reasons' => [],
            ]],
            hash('sha256', 'mulok-docx-import-fixture'),
            (string) $assignment->id,
            [],
            [],
            null,
            null,
            null,
            []
        );

        $this->assertSame(1, $result['question_count']);
        $this->assertSame(0, $result['pending_mapping_count']);
        $version = QuestionVersion::query()
            ->where('question_id', $result['question_ids'][0])
            ->firstOrFail();

        $mapping = data_get($version->metadata, 'curriculum_mapping');
        $this->assertSame('NOT_MAPPED', $mapping['status'] ?? null);
        $this->assertSame([], $mapping['requested_cp_ids'] ?? null);
        $this->assertSame([], $mapping['requested_outcome_ids'] ?? null);
        $this->assertDatabaseMissing('question_version_curriculum_mappings', [
            'question_version_id' => $version->id,
        ]);
        $this->assertDatabaseMissing('question_version_tenant_outcome_mappings', [
            'question_version_id' => $version->id,
        ]);
    }

}
