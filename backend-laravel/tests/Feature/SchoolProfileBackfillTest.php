<?php

namespace Tests\Feature;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Services\SchoolProfileBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SchoolProfileBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_reports_candidate_without_writing_profile(): void
    {
        $tenant = $this->createTenant();

        $result = app(SchoolProfileBackfillService::class)->run();

        $this->assertSame('dry-run', $result['mode']);
        $this->assertSame('ready_to_apply', $result['result']);
        $this->assertSame($tenant->id, $result['source_id']);
        $this->assertSame(0, SchoolProfile::count());
    }

    public function test_apply_copies_profile_and_branding_paths_and_is_idempotent(): void
    {
        $tenant = $this->createTenant([
            'short_name' => 'MI Contoh',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Jalan Madrasah',
            'village' => 'Kelurahan A',
            'district' => 'Kecamatan B',
            'city' => 'Jakarta Selatan',
            'province' => 'DKI Jakarta',
            'postal_code' => '12345',
            'website' => 'https://example.test',
            'principal_name' => 'Kepala Madrasah',
            'additional_info' => 'Catatan profil',
            'document_logo_path' => 'tenants/legacy/branding/document.png',
            'favicon_path' => 'tenants/legacy/branding/favicon.png',
            'logo_path' => 'tenants/legacy/branding/logo.png',
        ]);

        $service = app(SchoolProfileBackfillService::class);
        $created = $service->run(true);
        $this->assertSame('created', $created['result']);
        $this->assertSame(1, SchoolProfile::count());

        $profile = SchoolProfile::query()->sole();
        $this->assertSame($tenant->id, $profile->migration_source_id);
        $this->assertSame($tenant->name, $profile->name);
        $this->assertSame($tenant->nsm, $profile->nsm);
        $this->assertSame($tenant->npsn, $profile->npsn);
        $this->assertSame($tenant->logo_path, $profile->logo_path);
        $this->assertSame($tenant->document_logo_path, $profile->document_logo_path);
        $this->assertSame($tenant->favicon_path, $profile->favicon_path);

        $again = $service->run(true);
        $this->assertSame('already_migrated_noop', $again['result']);
        $this->assertSame(1, SchoolProfile::count());
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'name' => $tenant->name]);
    }

    public function test_backfill_fails_closed_when_no_non_system_tenant_exists(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected exactly one non-system Tenant row; found 0');

        app(SchoolProfileBackfillService::class)->run(true);
    }

    public function test_backfill_fails_closed_when_multiple_non_system_tenants_exist(): void
    {
        $this->createTenant(['code' => 'MADRASAH-A', 'nsm' => '111111111111', 'npsn' => '12345678']);
        $this->createTenant(['code' => 'MADRASAH-B', 'nsm' => '222222222222', 'npsn' => '87654321']);

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('Multiple local Tenant rows must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('found 2', $exception->getMessage());
            $this->assertSame(0, SchoolProfile::count());
        }
    }

    public function test_backfill_fails_closed_when_only_candidate_is_soft_deleted(): void
    {
        $tenant = $this->createTenant();
        $tenant->delete();

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('A soft-deleted candidate must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('soft-deleted', $exception->getMessage());
            $this->assertSame(0, SchoolProfile::withTrashed()->count());
        }
    }

    public function test_existing_unlinked_profile_is_not_overwritten_by_backfill(): void
    {
        $tenant = $this->createTenant();
        $existing = SchoolProfile::create([
            'name' => 'Existing local profile',
            'nsm' => $tenant->nsm,
            'status' => 'ACTIVE',
            'migration_source_id' => null,
        ]);

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('An unlinked local profile must not be overwritten or duplicated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not linked to the single legacy source', $exception->getMessage());
            $this->assertSame(1, SchoolProfile::count());
            $this->assertDatabaseHas('school_profiles', ['id' => $existing->id, 'name' => 'Existing local profile']);
        }
    }

    public function test_existing_profile_for_same_source_with_different_values_is_noop_and_never_overwritten(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Local profile edited after backfill',
            'nsm' => '222222222222',
            'npsn' => '87654321',
            'migration_source_id' => $tenant->id,
            'status' => 'ACTIVE',
        ]);

        $result = app(SchoolProfileBackfillService::class)->run(true);

        $this->assertSame('already_migrated_noop', $result['result']);
        $this->assertSame($profile->id, $result['profile_id']);
        $this->assertDatabaseHas('school_profiles', [
            'id' => $profile->id,
            'name' => 'Local profile edited after backfill',
            'nsm' => '222222222222',
            'npsn' => '87654321',
        ]);
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'name' => $tenant->name]);
    }

    public function test_existing_profile_with_different_provenance_fails_closed_without_second_profile(): void
    {
        $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Existing profile with other provenance',
            'migration_source_id' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'ACTIVE',
        ]);

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('A profile with different provenance must require explicit reconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not linked to the single legacy source', $exception->getMessage());
            $this->assertSame(1, SchoolProfile::count());
            $this->assertDatabaseHas('school_profiles', ['id' => $profile->id, 'name' => 'Existing profile with other provenance']);
        }
    }

    public function test_existing_inactive_profile_fails_closed_instead_of_becoming_a_noop(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Inactive local profile',
            'migration_source_id' => $tenant->id,
            'status' => 'INACTIVE',
        ]);

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('An inactive local profile must require explicit reconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not active', $exception->getMessage());
            $this->assertDatabaseHas('school_profiles', [
                'id' => $profile->id,
                'name' => 'Inactive local profile',
                'status' => 'INACTIVE',
            ]);
        }
    }

    public function test_reserved_system_identity_mismatch_is_rejected(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'Wrong reserved row',
            'code' => 'NOT_SYSTEM',
            'status' => 'ACTIVE',
        ]);
        $this->createTenant();

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('Reserved identity mismatch must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Reserved SYSTEM tenant identity', $exception->getMessage());
            $this->assertSame(0, SchoolProfile::count());
        }
    }

    public function test_existing_unlinked_profile_with_npsn_is_not_overwritten_by_backfill(): void
    {
        $tenant = $this->createTenant();
        $existing = SchoolProfile::create([
            'name' => 'Existing local profile',
            'nsm' => '222222222222',
            'npsn' => $tenant->npsn,
            'status' => 'ACTIVE',
            'migration_source_id' => null,
        ]);

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('An unlinked local profile must not be overwritten or duplicated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not linked to the single legacy source', $exception->getMessage());
            $this->assertSame(1, SchoolProfile::count());
            $this->assertDatabaseHas('school_profiles', ['id' => $existing->id, 'name' => 'Existing local profile']);
        }
    }

    public function test_soft_deleted_reserved_system_tenant_is_rejected(): void
    {
        $system = Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System',
            'code' => Tenant::SYSTEM_TENANT_CODE,
            'status' => 'ACTIVE',
        ]);
        $system->delete();
        $this->createTenant();

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('A soft-deleted reserved row must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('soft-deleted', $exception->getMessage());
            $this->assertSame(0, SchoolProfile::withTrashed()->count());
        }
    }

    public function test_artisan_command_defaults_to_dry_run(): void
    {
        $tenant = $this->createTenant();

        $this->artisan('cbt:school-profile-backfill')
            ->expectsOutputToContain('dry-run')
            ->expectsOutputToContain('ready_to_apply')
            ->assertExitCode(0);

        $this->assertSame(0, SchoolProfile::count());
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id]);
    }

    public function test_existing_soft_deleted_profile_for_same_source_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => $tenant->name,
            'nsm' => $tenant->nsm,
            'npsn' => $tenant->npsn,
            'migration_source_id' => $tenant->id,
            'status' => 'ACTIVE',
        ]);
        $profile->delete();

        try {
            app(SchoolProfileBackfillService::class)->run(true);
            $this->fail('A soft-deleted profile must not be treated as a successful no-op.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Existing local SchoolProfile is soft-deleted', $exception->getMessage());
            $this->assertSame(1, SchoolProfile::withTrashed()->count());
            $this->assertSame(0, SchoolProfile::count());
        }
    }

    private function createTenant(array $overrides = []): Tenant
    {
        return Tenant::create(array_merge([
            'name' => 'Madrasah Contoh',
            'code' => 'MI-CONTOH',
            'nsm' => '111111111111',
            'npsn' => '12345678',
            'address' => 'Alamat Madrasah',
            'phone' => '021123456',
            'email' => 'admin@example.test',
            'status' => 'ACTIVE',
        ], $overrides));
    }
}
