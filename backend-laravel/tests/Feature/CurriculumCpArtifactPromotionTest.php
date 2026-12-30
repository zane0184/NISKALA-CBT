<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Data\Audit\AuditActor;
use App\Livewire\Admin\CurriculumRegistryManagement;
use App\Models\AuditLog;
use App\Models\CurriculumReferenceSource;
use App\Models\MultiCurriculumVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class CurriculumCpArtifactPromotionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private MultiCurriculumVersion $version;
    private CurriculumReferenceSource $source;
    private string $artifactPath;
    private string $relativePath;
    private string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->tenantId = TenantContext::resolveDefaultTenantId();
        $context = new TenantContext();
        $context->setTenantId($this->tenantId);
        $this->app->instance(TenantContext::class, $context);

        $role = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $permission = Permission::query()->firstOrCreate(
            ['name' => 'curriculum.registry.verify-artifact'],
            ['label' => 'Verifikasi byte artefak CP resmi dan catat hasil audit']
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenantId,
            'is_active' => true,
        ]);
        $this->admin->roles()->attach($role->id);
        $this->actingAs($this->admin);

        $this->version = MultiCurriculumVersion::query()
            ->where('tenant_id', Tenant::SYSTEM_TENANT_ID)
            ->where('version_code', 'KMA-1503-2025')
            ->firstOrFail();
        $this->source = CurriculumReferenceSource::query()->findOrFail($this->version->source_id);

        $this->relativePath = 'testing-cp-promotion/'.uniqid('artifact-', true).'.zip';
        $this->artifactPath = storage_path('app/'.$this->relativePath);
        if (!is_dir(dirname($this->artifactPath))) {
            mkdir(dirname($this->artifactPath), 0770, true);
        }
        file_put_contents($this->artifactPath, 'trusted official KMA 1503 CP fixture');
        $this->source->forceFill([
            'archive_path' => $this->relativePath,
            'verification_status' => 'METADATA_VERIFIED',
            'checksum_sha256' => null,
            'verified_at' => null,
            'verified_by' => null,
        ])->save();

        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));
    }

    protected function tearDown(): void
    {
        if (isset($this->artifactPath) && is_file($this->artifactPath)) {
            @unlink($this->artifactPath);
        }
        config(['app.curriculum_cp_trusted_manifest' => null]);

        parent::tearDown();
    }

    public function test_empty_manifest_exposes_safe_diagnostic_and_keeps_admin_action_visible(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => null]);

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertSee('MANIFEST_MISSING')
            ->assertSee('Trusted manifest belum dikonfigurasi')
            ->assertSee('Verifikasi manual artefak CP (pemulihan)');

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
    }

    public function test_bundled_catalog_manifest_verifies_official_pdf_when_configured_manifest_is_empty(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => null]);
        $catalogRoot = resource_path('regulatory-catalog');
        $pdfDirectory = $catalogRoot.'/official';
        if (!is_dir($pdfDirectory)) {
            mkdir($pdfDirectory, 0770, true);
        }
        $pdfPath = $pdfDirectory.'/kma-1503-tahun-2025.pdf';
        $manifestPath = $catalogRoot.'/manifest.json';
        $bytes = 'bundled official KMA 1503 PDF fixture';
        file_put_contents($pdfPath, $bytes);
        file_put_contents($manifestPath, json_encode([
            'schema_version' => 1,
            'catalog_id' => 'niskala-cbt-regulatory-catalog',
            'verification' => ['algorithm' => 'SHA-256', 'hash_scope' => 'Exact uploaded PDF bytes'],
            'collections' => ['official_instruments' => ['kma-1503-tahun-2025'], 'references' => []],
            'documents' => [[
                'id' => 'kma-1503-tahun-2025',
                'document_class' => 'official_decision',
                'document_number' => $this->source->document_number,
                'path' => 'official/kma-1503-tahun-2025.pdf',
                'media_type' => 'application/pdf',
                'curriculum_components' => ['KURMER', 'KBC', 'PANCA_CINTA', 'PEMBELAJARAN_MENDALAM'],
                'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ]],
        ], JSON_THROW_ON_ERROR));

        try {
            $this->assertSame(hash('sha256', $bytes), app(\App\Services\Curriculum\OfficialCpArtifactVerifier::class)->verify($this->source));
        } finally {
            @unlink($pdfPath);
            @unlink($manifestPath);
            @rmdir($pdfDirectory);
            @rmdir($catalogRoot);
        }
    }

    public function test_malformed_manifest_exposes_safe_diagnostic_without_raw_exception(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => '{malformed']);

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertSee('MANIFEST_INVALID')
            ->assertDontSee('JsonException')
            ->assertDontSee('Stack trace')
            ->assertSee('Verifikasi manual artefak CP (pemulihan)');

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
    }

    public function test_invalid_bundled_catalog_manifest_fails_closed(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => null]);
        $catalogRoot = resource_path('regulatory-catalog');
        if (!is_dir($catalogRoot)) {
            mkdir($catalogRoot, 0770, true);
        }
        $manifestPath = $catalogRoot.'/manifest.json';
        file_put_contents($manifestPath, '{"schema_version":999}');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Trusted CP artifact manifest tidak valid.');
            app(\App\Services\Curriculum\OfficialCpArtifactVerifier::class)->verify($this->source);
        } finally {
            @unlink($manifestPath);
            @rmdir($catalogRoot);
        }
    }

    public function test_missing_artifact_exposes_safe_diagnostic_and_does_not_promote_status(): void
    {
        @unlink($this->artifactPath);

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertSee('ARTIFACT_MISSING')
            ->assertSee('File artefak belum tersedia');

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
        $this->assertNull($this->source->fresh()->checksum_sha256);
    }

    public function test_admin_without_verification_permission_does_not_see_explicit_action(): void
    {
        $permission = Permission::query()->where('name', 'curriculum.registry.verify-artifact')->firstOrFail();
        $this->admin->roles()->firstOrFail()->permissions()->detach($permission->id);

        $this->setTrustedManifest(str_repeat('a', 64));

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertDontSee('Verifikasi manual artefak CP (pemulihan)')
            ->assertDontSee('Jalankan verifikasi ulang dan catat audit');

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
    }

    public function test_manual_recovery_verification_does_not_require_phrase_confirmation(): void
    {
        Livewire::test(CurriculumRegistryManagement::class)
            ->call('verifyOfficialCpArtifact', (string) $this->version->id)
            ->assertHasNoErrors();

        $this->assertSame('ARTIFACT_CHECKSUM_VERIFIED', $this->source->fresh()->verification_status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_VERIFIED',
            'entity_id' => $this->source->id,
            'user_id' => $this->admin->id,
        ]);
    }

    public function test_verification_permission_is_required_even_for_admin_role(): void
    {
        $permission = Permission::query()->where('name', 'curriculum.registry.verify-artifact')->firstOrFail();
        $this->admin->roles()->firstOrFail()->permissions()->detach($permission->id);

        Livewire::test(CurriculumRegistryManagement::class)
            ->call('verifyOfficialCpArtifact', (string) $this->version->id)
            ->assertForbidden();

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
    }

    public function test_admin_with_a_second_role_is_denied_by_exact_role_guard(): void
    {
        $guru = Role::query()->firstOrCreate(
            ['name' => 'GURU'],
            ['label' => 'Guru']
        );
        $this->admin->roles()->attach($guru->id);

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertForbidden();

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
    }

    public function test_checksum_mismatch_fails_closed_and_writes_failure_audit(): void
    {
        $this->setTrustedManifest(str_repeat('a', 64));

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertSee('ARTIFACT_MISMATCH')
            ->assertSee('Checksum byte aktual tidak cocok')
            ->assertSee('Verifikasi manual artefak CP (pemulihan)')
            ->assertSee('Jalankan verifikasi ulang dan catat audit');

        Livewire::test(CurriculumRegistryManagement::class)
            ->call('verifyOfficialCpArtifact', (string) $this->version->id)
            ->assertHasErrors('verificationAction');

        $this->assertSame('METADATA_VERIFIED', $this->source->fresh()->verification_status);
        $this->assertNull($this->source->fresh()->checksum_sha256);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_VERIFICATION_FAILED',
            'entity_type' => 'CurriculumReferenceSource',
            'entity_id' => $this->source->id,
            'user_id' => $this->admin->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_VERIFIED',
            'entity_id' => $this->source->id,
        ]);
    }

    public function test_success_promotes_checksum_actor_timestamp_and_audit_atomically(): void
    {
        $expectedDigest = hash_file('sha256', $this->artifactPath);

        Livewire::test(CurriculumRegistryManagement::class)
            ->call('verifyOfficialCpArtifact', (string) $this->version->id)
            ->assertHasNoErrors();

        $source = $this->source->fresh();
        $this->assertSame('ARTIFACT_CHECKSUM_VERIFIED', $source->verification_status);
        $this->assertSame($expectedDigest, $source->checksum_sha256);
        $this->assertNotNull($source->verified_at);
        $this->assertSame((string) $this->admin->id, (string) $source->verified_by);

        $audit = AuditLog::query()
            ->where('action', 'CURRICULUM_CP_ARTIFACT_VERIFIED')
            ->where('entity_id', $this->source->id)
            ->firstOrFail();
        $this->assertSame((string) $this->admin->id, (string) $audit->user_id);
        $this->assertSame('USER', $audit->actor_type);
        $this->assertSame($expectedDigest, data_get($audit->new_values, 'checksum_sha256'));
        $this->assertSame('SUCCESS', data_get($audit->new_values, 'result'));
    }

    public function test_audit_write_failure_rolls_back_status_and_records_failed_attempt(): void
    {
        $this->app->instance(AuditService::class, new class extends AuditService {
            public function log(
                string $action,
                string $entityType,
                ?string $entityId = null,
                ?array $oldValues = null,
                ?array $newValues = null,
                ?AuditActor $actor = null
            ): void {
                if ($action === 'CURRICULUM_CP_ARTIFACT_VERIFIED') {
                    throw new RuntimeException('Simulated audit persistence failure.');
                }

                parent::log($action, $entityType, $entityId, $oldValues, $newValues, $actor);
            }
        });

        Livewire::test(CurriculumRegistryManagement::class)
            ->call('verifyOfficialCpArtifact', (string) $this->version->id)
            ->assertHasErrors('verificationAction');

        $source = $this->source->fresh();
        $this->assertSame('METADATA_VERIFIED', $source->verification_status);
        $this->assertNull($source->checksum_sha256);
        $this->assertNull($source->verified_at);
        $this->assertNull($source->verified_by);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_VERIFIED',
            'entity_id' => $this->source->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_VERIFICATION_FAILED',
            'entity_id' => $this->source->id,
            'user_id' => $this->admin->id,
        ]);
    }

    public function test_missing_official_regulatory_artifacts_remain_pending_without_legacy_urls(): void
    {
        foreach ([
            'Kepdirjen Pendis 9941 Tahun 2025',
            'Keputusan Kepala BKPDM 020 Tahun 2026',
        ] as $documentNumber) {
            $source = CurriculumReferenceSource::query()
                ->where('document_number', $documentNumber)
                ->firstOrFail();

            $this->assertSame('PENDING', $source->verification_status);
            $this->assertSame('', $source->source_uri);
            $this->assertFalse((bool) data_get($source->metadata, 'artifact_checksum_verified'));
            $this->assertSame([], data_get($source->metadata, 'verified_scope'));
            $this->assertStringContainsString('belum ditemukan', mb_strtolower((string) data_get($source->metadata, 'notes')));
        }
    }

    public function test_bundled_manifest_without_per_document_curriculum_components_verifies_exact_pdf_bytes(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => null]);
        $catalogRoot = resource_path('regulatory-catalog');
        $pdfDirectory = $catalogRoot.'/official';
        if (!is_dir($pdfDirectory)) {
            mkdir($pdfDirectory, 0770, true);
        }
        $pdfPath = $pdfDirectory.'/kma-1503-tahun-2025.pdf';
        $manifestPath = $catalogRoot.'/manifest.json';
        $bytes = 'bundled KMA fixture without curriculum component declaration';
        file_put_contents($pdfPath, $bytes);
        file_put_contents($manifestPath, json_encode([
            'schema_version' => 1,
            'catalog_id' => 'niskala-cbt-regulatory-catalog',
            'verification' => ['algorithm' => 'SHA-256', 'hash_scope' => 'Exact uploaded PDF bytes'],
            'collections' => ['official_instruments' => ['kma-1503-tahun-2025'], 'references' => []],
            'documents' => [[
                'id' => 'kma-1503-tahun-2025',
                'document_class' => 'official_decision',
                'document_number' => $this->source->document_number,
                'path' => 'official/kma-1503-tahun-2025.pdf',
                'media_type' => 'application/pdf',
                'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ]],
        ], JSON_THROW_ON_ERROR));

        try {
            $this->assertSame(
                hash('sha256', $bytes),
                app(\\App\\Services\\Curriculum\\OfficialCpArtifactVerifier::class)->verify($this->source)
            );
        } finally {
            @unlink($pdfPath);
            @unlink($manifestPath);
            @rmdir($pdfDirectory);
            @rmdir($catalogRoot);
        }
    }

    public function test_clean_install_bootstrap_promotes_only_verified_artifact_and_records_system_actor(): void
    {
        $promoted = app(\App\Services\Curriculum\CurriculumArtifactBootstrapVerifier::class)
            ->verifyAndPromote($this->source);

        $this->assertTrue($promoted);
        $source = $this->source->fresh();
        $this->assertSame('ARTIFACT_CHECKSUM_VERIFIED', $source->verification_status);
        $this->assertSame(hash_file('sha256', $this->artifactPath), $source->checksum_sha256);
        $this->assertNull($source->verified_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CURRICULUM_CP_ARTIFACT_BOOTSTRAP_VERIFIED',
            'entity_id' => $this->source->id,
            'actor_type' => 'SYSTEM',
            'actor_name_snapshot' => 'NISKALA curriculum clean-install bootstrap',
        ]);

        $this->assertFalse(app(\App\Services\Curriculum\CurriculumArtifactBootstrapVerifier::class)
            ->verifyAndPromote($source->fresh()), 'Repeated clean-install seeding must not duplicate successful audit events.');
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'CURRICULUM_CP_ARTIFACT_BOOTSTRAP_VERIFIED')
            ->where('entity_id', $this->source->id)
            ->count());

        Livewire::test(CurriculumRegistryManagement::class)
            ->assertDontSee('Verifikasi manual artefak CP (pemulihan)')
            ->assertDontSee('Jalankan verifikasi ulang dan catat audit');
    }

    private function setTrustedManifest(string $digest): void
    {
        config([
            'app.curriculum_cp_trusted_manifest' => json_encode([
                'Kementerian Agama Republik Indonesia|KMA 1503 Tahun 2025|2025-09-22' => [
                    'sha256' => $digest,
                    'archive_path' => $this->relativePath,
                    'byte_size' => filesize($this->artifactPath),
                    'curriculum_components' => ['KURMER', 'KBC', 'PANCA_CINTA', 'PEMBELAJARAN_MENDALAM'],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
