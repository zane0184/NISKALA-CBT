<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Data\School\ResolvedSchoolProfile;
use App\Models\LocalInstallationIdentity;
use App\Models\Tenant;
use App\Services\Reporting\ReportHeaderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportHeaderLocalProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_pdf_report_header_restores_unconstrained_metadata_and_original_proportions(): void
    {
        $rendered = view('reports.pdf.header', ['logoDataUri' => null])->render();

        $this->assertStringContainsString('.kop-table { width:100%; border-collapse:collapse; border:0; }', $rendered);
        $this->assertStringNotContainsString('table-layout:fixed', $rendered);
        $this->assertStringContainsString('.kop-logo { width:92px; min-width:92px; text-align:center; }', $rendered);
        $this->assertStringContainsString('.kop-logo img { width:82px; height:82px; object-fit:contain; vertical-align:middle; }', $rendered);
        $this->assertStringContainsString('.kop-meta, .kop-extra { margin:3px 0 0; font-size:8pt; line-height:1.35;', $rendered);
        $this->assertStringContainsString('overflow-wrap:break-word; word-wrap:break-word;', $rendered);
        $this->assertStringNotContainsString('white-space:nowrap', $rendered);
        $this->assertStringContainsString('.kop-address { margin:0; font-size:8.8pt; line-height:1.35;', $rendered);
    }

    public function test_report_header_resolves_document_logo_then_local_app_logo_without_tenant_context(): void
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Report Header',
            'code' => 'MI-REPORT-HEADER',
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'report-header-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'report.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $relativePath = 'tenants/' . $tenant->id . '/branding/app-logo.png';
        $absolutePath = storage_path('app/public/' . $relativePath);
        File::ensureDirectoryExists(dirname($absolutePath));
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
            true
        );
        $this->assertNotFalse($png);
        File::put($absolutePath, $png);

        $profile = new ResolvedSchoolProfile(
            (string) Str::uuid(),
            'Madrasah Report Header',
            'MI Report',
            'Alamat Uji',
            '111122223333',
            '12344321',
            '021123456',
            'uji@example.test',
            $relativePath,
            'tenants/' . $tenant->id . '/branding/missing-document-logo.png',
            null,
            'school_profile',
        );

        $logo = app(ReportHeaderService::class)->getLocalLogoDataUri($profile);

        $this->assertSame('data:image/png;base64,' . base64_encode($png), $logo);
        $this->assertNull(app(ReportHeaderService::class)->getLocalLogoDataUri(null));

        File::deleteDirectory(storage_path('app/public/tenants/' . $tenant->id));
    }
}
