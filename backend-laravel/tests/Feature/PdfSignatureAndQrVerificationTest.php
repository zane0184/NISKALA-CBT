<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\SchoolProfile;
use App\Support\DocumentVerificationQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('local');
        $url = DocumentVerificationQr::signUrl(['r' => 'G', 's' => 'Guru Uji', 'i' => '198101012010011001', 'd' => 'Laporan Hasil Ujian', 'u' => 'Asesmen Sumatif', 'm' => 'Matematika', 'k' => 'Kelas 6A', 't' => now()->timestamp]);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->assertLessThanOrEqual(125, strlen($url));
        [$id, $signature] = explode('.', $token, 2);
        Storage::disk('local')->assertExists("qr-verifications/{$id}.json");
        $stored = json_decode(Storage::disk('local')->get("qr-verifications/{$id}.json"), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('Guru Mata Pelajaran', $stored['role']);
        $this->assertSame('Guru Uji', $stored['signer_name']);
        $this->assertSame('198101012010011001', $stored['signer_nip']);
        $this->assertSame('Laporan Hasil Ujian', $stored['document_type']);
        $this->assertSame('Asesmen Sumatif', $stored['exam_title']);
        $this->assertSame('Matematika', $stored['subject_name']);
        $this->assertSame('Kelas 6A', $stored['class_name']);
        $this->assertSame((string) now()->timestamp, $stored['issued_at']);
        $this->assertSame(strtoupper($signature), $stored['verification_code']);
        $verified = DocumentVerificationQr::verify($token);

        $this->assertSame('Guru Mata Pelajaran', $verified['role']);
        $this->assertSame('Guru Uji', $verified['signer_name']);
        $this->assertSame('Laporan Hasil Ujian', $verified['document_type']);
        $this->assertSame(now()->timestamp, (int) $verified['issued_at']);
        $this->assertNotSame('', $verified['verification_code']);
        $this->assertSame('198101012010011001', $verified['signer_nip']);
        $this->assertSame('Asesmen Sumatif', $verified['exam_title']);
        $this->assertSame('Matematika', $verified['subject_name']);
        $this->assertSame('Kelas 6A', $verified['class_name']);
        $forged = ($id[0] === 'a' ? 'b' : 'a').substr($id, 1).'.'.$signature;
        $this->assertNull(DocumentVerificationQr::verify($forged));
        $this->assertStringContainsString('<svg', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('width="88pt" height="88pt"', DocumentVerificationQr::svg($url));
        $this->assertStringContainsString('<rect', DocumentVerificationQr::svg($url));
        $dataUri = DocumentVerificationQr::dataUri($url);
        $this->assertStringStartsWith('data:image/png;base64,', $dataUri);
        $pngBinary = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);
        $this->assertIsString($pngBinary);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($pngBinary, 0, 8));
        $pngImage = imagecreatefromstring($pngBinary);
        $this->assertNotFalse($pngImage);
        $this->assertSame(240, imagesx($pngImage));
        $this->assertSame(240, imagesy($pngImage));
        imagedestroy($pngImage);
    }

    public function test_public_verification_route_accepts_valid_signature_and_rejects_forgery(): void
    {
        Storage::fake('local');
        $url = DocumentVerificationQr::signUrl([
            'd' => 'Laporan Hasil Ujian', 'u' => 'Asesmen Sumatif', 'm' => 'Matematika',
            'k' => 'Kelas 6A', 't' => now()->timestamp,
        ]);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->get('/v/'.$token)->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false)
            ->assertSee('Nama Ujian')->assertSee('Mata Pelajaran')->assertSee('Kelas / Rombel')->assertSee('Kepala Madrasah');

        $forged = substr($token, 0, -1).(str_ends_with($token, 'A') ? 'B' : 'A');
        $this->get('/v/'.$forged)->assertForbidden();
    }

    public function test_teacher_performance_verification_hides_empty_exam_fields_and_shows_supervisor_role(): void
    {
        Storage::fake('local');
        $url = DocumentVerificationQr::signUrl([
            'role' => 'Pengawas Madrasah',
            'signer_name' => 'Pengawas Uji',
            'signer_nip' => '198101012010011001',
            'document_type' => 'Rekap Rapor Kinerja Guru',
            'exam_title' => '-',
            'subject_name' => '-',
            'class_name' => 'Seluruh Guru Madrasah',
        ]);
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        $response = $this->get('/v/'.$token)->assertOk()
            ->assertSee('Rekap Rapor Kinerja Guru')
            ->assertSee('Cakupan Dokumen')
            ->assertSee('Seluruh Guru Madrasah')
            ->assertSee('Pengawas Madrasah')
            ->assertDontSee('Nama Ujian')
            ->assertDontSee('Mata Pelajaran');

        $this->assertStringNotContainsString('NAMA UJIAN', strtoupper($response->getContent()));
        $this->assertStringNotContainsString('MATA PELAJARAN', strtoupper($response->getContent()));

        $stored = json_decode(Storage::disk('local')->allFiles('qr-verifications')
            ? Storage::disk('local')->get(Storage::disk('local')->allFiles('qr-verifications')[0])
            : '{}', true);
        $this->assertSame('Pengawas Madrasah', $stored['role']);

        $dashboard = file_get_contents(app_path('Livewire/Kamad/KamadDashboard.php'));
        $this->assertStringContainsString("'role' => 'Pengawas Madrasah'", $dashboard);
    }

    public function test_compact_tokens_fit_madrasah_hosts_and_reject_forgery(): void
    {
        Storage::fake('local');
        foreach (['https://madrasah.sch.id', 'https://madrasah-negeri-contoh.sch.id', 'https://subdomain-panjang.nama-madrasah-kabupaten.sch.id'] as $host) {
            \Illuminate\Support\Facades\URL::forceRootUrl($host);
            $url = DocumentVerificationQr::signUrl(['t' => 'exam', 'd' => now()->format('Ymd')]);
            $this->assertLessThanOrEqual(125, strlen($url));
            $token = basename((string) parse_url($url, PHP_URL_PATH));
            $this->assertSame('Kepala Madrasah', DocumentVerificationQr::verify($token)['role']);
            $this->assertStringContainsString('<svg', DocumentVerificationQr::svg($url));
            \Illuminate\Support\Facades\URL::forceRootUrl(null);
            $renderedPdfPartial = view('reports.pdf.partials.signature-block', [
                'documentType' => 'Laporan Hasil Ujian',
                'examTitle' => 'Asesmen Sumatif',
                'subjectName' => 'Matematika',
                'className' => 'Kelas 6A',
            ])->render();
            $this->assertStringContainsString('data:image/png;base64,', $renderedPdfPartial);
            $this->get('/v/'.$token)->assertOk()->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
            $forged = substr($token, 0, -1).strtr(substr($token, -1), 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_', 'QRSTUVWXYZabcdefABCDEFGHIJKLMNOPwxyz0123456789-_ghijklmnopqrstuv');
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

    public function test_principal_nip_persists_in_existing_profile_metadata_and_renders_in_pdf_signature(): void
    {
        $profile = new SchoolProfile();
        $profile->forceFill([
            'name' => 'Madrasah Uji',
            'additional_info' => 'Catatan profil lama',
            'principal_nip' => '198001012005011001',
        ]);
        $profile->save();

        $profile->refresh();
        $this->assertSame('198001012005011001', $profile->principal_nip);
        $this->assertSame('Catatan profil lama', $profile->additional_info);

        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Laporan Hasil Ujian',
        ])->render();

        $this->assertStringContainsString('NIP. 198001012005011001', $rendered);
        $visibleText = html_entity_decode(strip_tags(preg_replace('/<img\\b[^>]*>/i', '', $rendered)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringNotContainsString('NIK', $visibleText);
    }

    public function test_empty_signer_identity_is_rendered_as_nip_dash_without_nik_label(): void
    {
        $profile = new SchoolProfile();
        $profile->forceFill(['name' => 'Madrasah Uji', 'principal_name' => 'Kepala Madrasah']);
        $profile->save();

        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Laporan Hasil Ujian',
        ])->render();

        $this->assertSame(2, substr_count($rendered, 'NIP. -'));
        $this->assertStringNotContainsString('NIK', $rendered);
    }

    public function test_qr_issued_at_uses_madrasah_local_timezone_and_resolves_classroom(): void
    {
        Storage::fake('local');
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-14 16:11:30', 'UTC'));

        try {
            $rendered = view('reports.pdf.partials.signature-block', [
                'schoolProfile' => (object) ['timezone' => 'Asia/Makassar'],
                'tenant' => (object) ['timezone' => 'Asia/Jakarta'],
                'results' => collect([(object) ['classroom' => (object) ['name' => 'Kelas 6B']]]),
                'documentType' => 'Laporan Hasil Ujian',
            ])->render();

            $expectedIssuedAt = '15 Desember 2026 00:11:30 WITA';
            $verificationFiles = Storage::disk('local')->allFiles('qr-verifications');

            $this->assertCount(2, $verificationFiles);
            foreach ($verificationFiles as $file) {
                $stored = json_decode(Storage::disk('local')->get($file), true, 16, JSON_THROW_ON_ERROR);
                $this->assertSame($expectedIssuedAt, $stored['issued_at']);
                $this->assertSame('Kelas 6B', $stored['class_name']);
            }

            $this->assertStringContainsString('Dicetak secara elektronik: '.$expectedIssuedAt, $rendered);
            $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
            $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_signature_table_is_symmetric_and_renders_left_aligned_95px_png_qr_codes_with_tight_underlined_names(): void
    {
        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Laporan Hasil Ujian',
        ])->render();

        $this->assertStringContainsString('class="signature-table"', $rendered);
        $this->assertStringContainsString('<colgroup><col style="width: 50%"><col style="width: 50%"></colgroup>', $rendered);
        $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
        $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        $this->assertStringNotContainsString('<p style="margin: 0; padding: 0; text-align: center;"><img', $rendered);
        $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
        $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        $this->assertStringNotContainsString('<p style="margin: 0; padding: 0; text-align: center;"><img', $rendered);
        $this->assertSame(2, substr_count($rendered, 'data:image/png;base64,'));
        preg_match_all('/src="data:image\\/png;base64,([^"]+)"/', $rendered, $qrMatches);
        $this->assertCount(2, $qrMatches[1]);
        $this->assertNotSame($qrMatches[1][0], $qrMatches[1][1]);
        $this->assertSame(2, substr_count($rendered, 'padding: 4px 0 6px 0; border: none;'));
        $this->assertSame(6, substr_count($rendered, 'class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;'));
        $this->assertSame(6, substr_count($rendered, 'text-align: left; white-space: nowrap;'));
        $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
        $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        $this->assertSame(2, substr_count($rendered, 'padding: 4px 0 6px 0; border: none;'));
        $this->assertStringContainsString('>Mengetahui,</div>', $rendered);
        $this->assertStringContainsString('>Kepala Madrasah</div>', $rendered);
        $this->assertStringContainsString('>Guru Mata Pelajaran</div>', $rendered);
        $this->assertStringContainsString('NIP. -</div>', $rendered);
        $this->assertSame(2, substr_count($rendered, 'font-size: 9.5px; color: #334155;">NIP. -</div>'));
        $this->assertStringContainsString('text-align: left', $rendered);
        $this->assertSame(2, substr_count($rendered, 'text-decoration: underline; margin-bottom: 2px;'));
        $this->assertStringContainsString('margin-top: 18px; width: 100%;', $rendered);
        $this->assertStringContainsString('padding: 0 8px 6px 8px; border: none;', $rendered);
        $this->assertSame(2, substr_count($rendered, 'NIP. -'));
        $this->assertStringContainsString('Dicetak secara elektronik:', $rendered);
    }

    public function test_all_four_assessment_pdf_templates_forward_complete_qr_metadata_for_both_signers(): void
    {
        Storage::fake('local');

        $templates = [
            'student-results' => ['examTitle' => 'Asesmen Sumatif', 'subjectName' => 'Matematika', 'className' => 'Kelas 6A'],
            'exam-results' => ['examTitle' => 'Asesmen Sumatif', 'subjectName' => 'Matematika', 'className' => 'Kelas 6A'],
            'item-analysis' => ['examTitle' => 'Asesmen Sumatif', 'subjectName' => 'Matematika', 'className' => 'Kelas 6A'],
            'exam-summary' => ['examTitle' => 'Asesmen Sumatif', 'subjectName' => 'Matematika', 'className' => 'Kelas 6A'],
        ];

        foreach ($templates as $template => $metadata) {
            $source = file_get_contents(resource_path('views/reports/pdf/'.$template.'.blade.php'));

            foreach (['examTitle', 'subjectName', 'className'] as $field) {
                $this->assertStringContainsString("'{$field}' =>", $source, $template.' must forward '.$field);
                $this->assertStringNotContainsString("'{$field}' => '-'", $source, $template.' must not hardcode a dash for '.$field);
            }

            view('reports.pdf.partials.signature-block', array_merge($metadata, [
                'documentType' => 'Laporan '.$template,
            ]))->render();

            $verificationFiles = Storage::disk('local')->allFiles('qr-verifications');
            $this->assertCount(2, $verificationFiles, $template.' must issue both signer QR records');

            foreach ($verificationFiles as $file) {
                $stored = json_decode(Storage::disk('local')->get($file), true, 16, JSON_THROW_ON_ERROR);
                $this->assertContains($stored['role'], ['Kepala Madrasah', 'Guru Mata Pelajaran']);
                $this->assertSame('Asesmen Sumatif', $stored['exam_title'], $template);
                $this->assertSame('Matematika', $stored['subject_name'], $template);
                $this->assertSame('Kelas 6A', $stored['class_name'], $template);
            }

            Storage::disk('local')->delete($verificationFiles);
        }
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
        $this->assertStringContainsString('data:image/png;base64,', $rendered);
        $this->assertSame(2, substr_count($rendered, 'NIP. -'));
        $this->assertStringNotContainsString('NIK', $rendered);
    }
    public function test_item_analysis_and_minutes_share_the_left_aligned_signature_partial(): void
    {
        $itemAnalysis = file_get_contents(resource_path('views/reports/pdf/item-analysis.blade.php'));
        $minutes = file_get_contents(resource_path('views/reports/pdf/berita-acara.blade.php'));

        $this->assertStringContainsString("@include('reports.pdf.partials.signature-block'", $itemAnalysis);
        $this->assertStringContainsString("@include('reports.pdf.partials.signature-block'", $minutes);
        $this->assertStringNotContainsString('Dicetak pada:', $itemAnalysis);
        $this->assertStringNotContainsString('class="signatures"', $minutes);

        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Berita Acara Pelaksanaan Ujian',
            'signaturePrincipalName' => 'Kepala Uji',
            'signaturePrincipalNip' => '198001012005011001',
            'signatureTeacherName' => 'Proktor Uji',
            'signatureTeacherNip' => '198101012010011001',
            'signatureLeftHeading' => 'Mengetahui,',
            'signatureLeftRole' => 'Kepala Madrasah',
            'signatureRightHeading' => 'Jakarta, 17 Desember 2026',
            'signatureRightRole' => 'Pengawas / Proktor',
            'signaturePrincipalQrDataUri' => 'data:image/png;base64,LEFT',
            'signatureTeacherQrDataUri' => 'data:image/png;base64,RIGHT',
        ])->render();

        $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
        $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        $this->assertSame(8, substr_count($rendered, 'width: 245px; display: inline-block; text-align: left;'));
        $this->assertSame(6, substr_count($rendered, 'width: 245px; display: inline-block; text-align: left; white-space: nowrap;'));
        $this->assertStringContainsString('>Mengetahui,</div>', $rendered);
        $this->assertStringContainsString('>Kepala Madrasah</div>', $rendered);
        $this->assertStringContainsString('>Pengawas / Proktor</div>', $rendered);
        $this->assertStringContainsString('>Kepala Uji</div>', $rendered);
        $this->assertStringContainsString('>Proktor Uji</div>', $rendered);
        $this->assertStringContainsString('NIP. 198001012005011001', $rendered);
        $this->assertStringContainsString('NIP. 198101012010011001', $rendered);
    }

    public function test_report_export_filename_builders_are_descriptive_and_do_not_embed_record_uuids(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Api/V1/ReportController.php'));
        $this->assertStringContainsString("readableReportFilename('Rekap_Nilai'", $controller);
        $this->assertStringContainsString("readableReportFilename('Hasil_Ujian'", $controller);
        $this->assertStringContainsString("readableReportFilename('Ringkasan_Ujian'", $controller);
        $this->assertStringNotContainsString('\'exam_results_\' . $exam->id', $controller);
        $this->assertStringNotContainsString('\'student_results_\' . $student->id', $controller);
        $this->assertStringNotContainsString('\'exam_summary_\' . $exam->id', $controller);
        $this->assertStringContainsString('private function subjectFilenameSegment(?string $subjectName): string', $controller);
        $this->assertStringContainsString("'ilmu pengetahuan alam dan sosial' => 'IPAS'", $controller);
        $this->assertStringContainsString('private function readableReportFilename(string $prefix, array $parts, string $extension): string', $controller);

        $reflection = new \ReflectionClass(\App\Http\Controllers\Api\V1\ReportController::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $filenameBuilder = $reflection->getMethod('readableReportFilename');
        foreach ([
            ['Rekap_Nilai', [str_repeat('Matematika ', 8), 'Kelas 6A'], 'xlsx'],
            ['Hasil_Ujian', [str_repeat('Nama Siswa ', 5), str_repeat('Ilmu Pengetahuan Alam ', 4), 'Kelas 6A'], 'pdf'],
            ['Ringkasan_Ujian', [str_repeat('Ilmu Pengetahuan Alam ', 4), 'Kelas 6A'], 'pdf'],
        ] as [$prefix, $parts, $extension]) {
            $filename = $filenameBuilder->invoke($instance, $prefix, $parts, $extension);
            $this->assertLessThanOrEqual(65, strlen($filename));
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $filename);
            $this->assertSame(1, substr_count($filename, 'kelas'));
        }
    }

    public function test_report_subject_filename_segments_cover_kemenag_diknas_and_long_subject_fallbacks(): void
    {
        $reflection = new \ReflectionClass(\App\Http\Controllers\Api\V1\ReportController::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $segmentBuilder = $reflection->getMethod('subjectFilenameSegment');
        $filenameBuilder = $reflection->getMethod('readableReportFilename');

        foreach ([
            ['Ilmu Pengetahuan Alam dan Sosial', 'IPAS'],
            ['Pendidikan Agama Islam dan Budi Pekerti', 'PAIBP'],
            ['Sejarah Kebudayaan Islam', 'SKI'],
            ["Al-Qur'an Hadis", 'QH'],
            ['Pendidikan Jasmani, Olahraga, dan Kesehatan', 'PJOK'],
            ['Teknik Produksi dan Pengolahan Hasil Pertanian', 'TPPHP'],
        ] as [$subject, $expected]) {
            $this->assertSame($expected, $segmentBuilder->invoke($instance, $subject), $subject);
            $filename = $filenameBuilder->invoke($instance, 'Rekap_Nilai', [$subject, 'Kelas 6-A'], 'pdf');
            $this->assertStringContainsString('_'.$expected.'_kelas_6_a.pdf', $filename);
            $this->assertLessThanOrEqual(65, strlen($filename));
        }

        $studentFilename = $filenameBuilder->invoke($instance, 'Hasil_Ujian', [
            'Marwa Tsuraya', 'Pendidikan Agama Islam dan Budi Pekerti', 'Kelas 10-A',
        ], 'pdf');
        $this->assertSame('Hasil_Ujian_marwa_tsuraya_PAIBP_kelas_10_a.pdf', $studentFilename);
    }

}
