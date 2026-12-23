<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\MultiCurriculumStructure;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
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
            'cp' => \\Illuminate\\Support\\Facades\\DB::table('multi_learning_outcomes')
                ->where('outcome_type', 'CP')->count(),
            'tenant_outcomes' => \\Illuminate\\Support\\Facades\\DB::table('tenant_learning_outcomes')->count(),
            'registrations' => \\Illuminate\\Support\\Facades\\DB::table('tenant_curriculum_registrations')->count(),
            'subjects' => \\Illuminate\\Support\\Facades\\DB::table('subjects')->count(),
        ];

        $firstSeed = $snapshot();
        $this->assertSame(103, $firstSeed['cp']);
        $this->assertSame(0, $firstSeed['tenant_outcomes']);

        $mulokCpIds = \\Illuminate\\Support\\Facades\\DB::table('multi_learning_outcomes')
            ->where('outcome_type', 'CP')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.subject_code')) = ?", ['MUATAN_LOKAL'])
            ->pluck('id');

        // The three MI phases each contain two generic local-content CP
        // elements, but none may be projected into active TP/ATP mappings
        // until the madrasah validates its local content.
        $this->assertCount(6, $mulokCpIds);
        $this->assertSame(
            0,
            \\Illuminate\\Support\\Facades\\DB::table('tenant_learning_outcomes')
                ->whereIn('parent_cp_id', $mulokCpIds)
                ->count()
        );

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($firstSeed, $snapshot(), 'Running DatabaseSeeder twice must be idempotent.');
        $this->assertSame(
            0,
            \\Illuminate\\Support\\Facades\\DB::table('tenant_learning_outcomes')
                ->whereIn('outcome_type', ['TP', 'ATP'])
                ->count(),
            'The KBC master seeder must not fabricate TP/ATP or mark synthetic outcomes as verified.'
        );
        $this->assertSame(
            0,
            \\Illuminate\\Support\\Facades\\DB::table('learning_outcome_structure_mappings')->count(),
            'Seeder execution must not leave partial structure mappings.'
        );
    }

}
