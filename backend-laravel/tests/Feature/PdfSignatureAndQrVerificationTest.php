<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Support\DocumentVerificationQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdfSignatureAndQrVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_qr_svg_and_hmac_payload_are_valid_and_tampering_is_rejected(): void
    {
        $url = DocumentVerificationQr::signUrl([
            'type' => 'Laporan Hasil Ujian',
            'school' => 'Madrasah Uji',
            'signer' => 'Kepala Madrasah',
            'issued_at' => now()->toIso8601String(),
        ]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $verified = DocumentVerificationQr::verify($query['payload'], $query['sig']);

        $this->assertSame('Madrasah Uji', $verified['school']);
        $this->assertNull(DocumentVerificationQr::verify($query['payload'], str_repeat('A', 43)));
        $this->assertStringContainsString('<svg', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('<rect', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('data:image/svg+xml;base64,', DocumentVerificationQr::dataUri($url));
    }

    public function test_public_verification_route_accepts_valid_signature_and_rejects_forgery(): void
    {
        $url = DocumentVerificationQr::signUrl(['type' => 'Laporan Hasil Ujian', 'school' => 'Madrasah Uji', 'signer' => 'Kepala Madrasah', 'issued_at' => now()->toIso8601String()]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get('/verify/document?'.http_build_query($query))->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
        $this->get('/verify/document?'.http_build_query(['payload' => $query['payload'], 'sig' => str_repeat('A', 43)]))->assertForbidden();
    }

    public function test_four_assessment_pdf_templates_include_the_signature_partial(): void
    {
        foreach (['student-results', 'item-analysis', 'exam-results', 'exam-summary'] as $template) {
            $source = file_get_contents(resource_path('views/reports/pdf/'.$template.'.blade.php'));
            $this->assertStringContainsString("reports.pdf.partials.signature-block", $source, $template);
        }
        $partial = file_get_contents(resource_path('views/reports/pdf/partials/signature-block.blade.php'));
        $this->assertStringContainsString('Kepala Madrasah', $partial);
        $this->assertStringContainsString('Guru Mata Pelajaran', $partial);
        $this->assertStringContainsString('translatedFormat', $partial);
    }
}