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
        $url = DocumentVerificationQr::signUrl(['t' => 'exam', 'd' => now()->format('Ymd')]);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $verified = DocumentVerificationQr::verify($token);

        $this->assertSame('exam', $verified['t']);
        $forged = substr($token, 0, -1).(str_ends_with($token, 'A') ? 'B' : 'A');
        $this->assertNull(DocumentVerificationQr::verify($forged));
        $this->assertStringContainsString('<svg', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('<rect', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('data:image/svg+xml;base64,', DocumentVerificationQr::dataUri($url));
    }

    public function test_public_verification_route_accepts_valid_signature_and_rejects_forgery(): void
    {
        $url = DocumentVerificationQr::signUrl(['t' => 'exam', 'd' => now()->format('Ymd')]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get('/verify/document?'.http_build_query($query))->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
        $this->get('/verify/document?'.http_build_query(['payload' => $query['payload'], 'sig' => str_repeat('A', 43)]))->assertForbidden();
    }

    public function test_compact_tokens_fit_madrasah_hosts_and_reject_forgery(): void
    {
        foreach (['https://madrasah.sch.id', 'https://madrasah-negeri-contoh.sch.id', 'https://subdomain-panjang.nama-madrasah-kabupaten.sch.id'] as $host) {
            \Illuminate\Support\Facades\URL::forceRootUrl($host);
            $url = DocumentVerificationQr::signUrl(['t' => 'exam', 'd' => now()->format('Ymd')]);
            $this->assertLessThanOrEqual(134, strlen($url));
            $token = basename((string) parse_url($url, PHP_URL_PATH));
            $this->assertSame('exam', DocumentVerificationQr::verify($token)['t']);
            $this->assertStringContainsString('<svg', DocumentVerificationQr::svg($url));
            $renderedPdfPartial = view('reports.pdf.partials.signature-block', ['documentType' => 'Laporan Hasil Ujian'])->render();
            $this->assertStringContainsString('data:image/svg+xml;base64,', $renderedPdfPartial);
            $this->get('/v/'.$token)->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
            $forged = substr($token, 0, -1).(str_ends_with($token, 'A') ? 'B' : 'A');
            $this->get('/v/'.$forged)->assertForbidden();
        }
        \Illuminate\Support\Facades\URL::forceRootUrl(null);
    }

    public function test_legacy_query_verification_url_remains_supported(): void
    {
        $payload = rtrim(strtr(base64_encode(gzdeflate(json_encode(['t' => 'exam', 'd' => now()->format('Ymd')]), 9)), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, (string) config('app.key'), true)), '+/', '-_'), '=');
        $this->get('/verify/document?'.http_build_query(['payload' => $payload, 'sig' => $sig]))
            ->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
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

        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Laporan Hasil Ujian',
        ])->render();
        $this->assertStringContainsString('Kepala Madrasah', $rendered);
        $this->assertStringContainsString('Guru Mata Pelajaran', $rendered);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $rendered);
        $this->assertStringContainsString('NIP / NIK:', $rendered);
    }
}