<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\SchoolProfile;
use App\Support\DocumentVerificationQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
        $this->assertSame(27, strlen($token));
        $this->assertLessThanOrEqual(58, strlen($url));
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
        $matrix = (new \ReflectionMethod(DocumentVerificationQr::class, 'encode'))->invoke(null, $url, 'Q');
        $matrixSize = count($matrix);
        $this->assertLessThanOrEqual(37, $matrixSize, 'Compact verification URL must fit QR matrix version 5 or smaller.');
        $moduleSize = max(6, (int) floor(320 / $matrixSize));
        $expectedCanvasSize = ($matrixSize + 8) * $moduleSize;
        $this->assertSame($expectedCanvasSize, imagesx($pngImage));
        $this->assertSame($expectedCanvasSize, imagesy($pngImage));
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
            $token = basename((string) parse_url($url, PHP_URL_PATH));
            $this->assertSame(27, strlen($token));
            if ($host === 'https://madrasah.sch.id') {
                $this->assertLessThanOrEqual(58, strlen($url));
            }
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
            $this->get('/v/'.strtoupper($token))->assertForbidden();
        }
        \Illuminate\Support\Facades\URL::forceRootUrl(null);
    }

    public function test_legacy_full_sha256_path_token_remains_supported(): void
    {
        Storage::fake('local');
        $id = 'abcdef0123456789abcdef01';
        $signature = hash_hmac('sha256', $id, (string) config('app.key'));
        Storage::disk('local')->put("qr-verifications/{$id}.json", json_encode([
            'role' => 'Kepala Madrasah',
            'signer_name' => 'Kepala Uji',
            'signer_nip' => '-',
            'document_type' => 'Laporan Uji',
            'exam_title' => '-',
            'subject_name' => '-',
            'class_name' => 'Kelas 6A',
            'issued_at' => (string) now()->timestamp,
            'verification_code' => strtoupper($signature),
        ], JSON_THROW_ON_ERROR));

        $this->get('/v/'.$id.'.'.$signature)->assertOk()
            ->assertSee('DOKUMEN SAH &amp; TERVERIFIKASI', false);
        $this->get('/v/'.$id.'.'.strtoupper($signature))->assertForbidden();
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
        // QR image bytes are base64 and may coincidentally contain the
        // character sequence "NIK"; inspect rendered markup, not binary payloads.
        $visibleMarkup = preg_replace('/src="data:image\\/[^"]+"/', 'src="[embedded-image]"', $rendered) ?? $rendered;
        $this->assertStringNotContainsString('NIK', $visibleMarkup);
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

    public function test_signature_table_mirrors_245px_inner_containers_to_outer_column_edges(): void
    {
        $rendered = view('reports.pdf.partials.signature-block', [
            'documentType' => 'Laporan Hasil Ujian',
            'signaturePrincipalName' => 'Kepala Uji',
            'signaturePrincipalNip' => '198001012005011001',
            'signatureTeacherName' => 'Guru Uji',
            'signatureTeacherNip' => '198101012010011001',
            'signaturePrincipalQrDataUri' => 'data:image/png;base64,LEFT',
            'signatureTeacherQrDataUri' => 'data:image/png;base64,RIGHT',
        ])->render();

        $this->assertStringContainsString('class="signature-table"', $rendered);
        $this->assertStringContainsString('<colgroup><col style="width: 50%"><col style="width: 50%"></colgroup>', $rendered);
        $this->assertStringContainsString('class="signature-inner" style="width: 245px; margin: 0 auto 0 0; text-align: left;"', $rendered);
        $this->assertStringContainsString('class="signature-inner" style="width: 245px; margin: 0 0 0 auto; text-align: left;"', $rendered);
        $this->assertSame(2, substr_count($rendered, 'width="95" height="95"'));
        $this->assertSame(2, substr_count($rendered, 'width: 95px; height: 95px; display: block; margin: 6px 0;'));
        $this->assertSame(2, substr_count($rendered, 'text-decoration: underline; margin-bottom: 2px; white-space: nowrap;'));
        $this->assertSame(2, substr_count($rendered, 'font-size: 9.5px; color: #334155; white-space: nowrap;'));
        $this->assertStringContainsString('>Mengetahui,</div>', $rendered);
        $this->assertStringContainsString('>Kepala Madrasah</div>', $rendered);
        $this->assertStringContainsString('>Guru Mata Pelajaran</div>', $rendered);
        $this->assertStringContainsString('>Kepala Uji</div>', $rendered);
        $this->assertStringContainsString('>Guru Uji</div>', $rendered);
        $this->assertStringContainsString('NIP. 198001012005011001', $rendered);
        $this->assertStringContainsString('NIP. 198101012010011001', $rendered);
        $this->assertStringContainsString('margin-top: 18px; width: 100%;', $rendered);
        $this->assertStringContainsString('Dicetak secara elektronik:', $rendered);

        $teacherPerformance = file_get_contents(resource_path('views/reports/pdf/teacher-performance.blade.php'));
        $this->assertStringContainsString('.signature-block td:first-child { text-align: left; }', $teacherPerformance);
        $this->assertStringContainsString('.signature-block td:last-child { text-align: right; }', $teacherPerformance);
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
        $this->assertStringContainsString('class="signature-inner" style="width: 245px; margin: 0 auto 0 0; text-align: left;"', $rendered);
        $this->assertStringContainsString('class="signature-inner" style="width: 245px; margin: 0 0 0 auto; text-align: left;"', $rendered);
        $this->assertSame(2, substr_count($rendered, 'text-decoration: underline; margin-bottom: 2px; white-space: nowrap;'));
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


    public function test_qr_encoder_supports_iso_versions_one_through_twelve_at_q_and_h(): void
    {
        $encoder = new \ReflectionMethod(DocumentVerificationQr::class, 'encode');
        $encoder->setAccessible(true);
        $capacities = [
            'Q' => [1 => 11, 2 => 20, 3 => 32, 4 => 46, 5 => 60, 6 => 74, 7 => 86, 8 => 108, 9 => 130, 10 => 151, 11 => 177, 12 => 203],
            'H' => [1 => 7, 2 => 14, 3 => 24, 4 => 34, 5 => 44, 6 => 58, 7 => 64, 8 => 84, 9 => 98, 10 => 119, 11 => 137, 12 => 155],
        ];

        foreach ($capacities as $ecc => $versions) {
            foreach ($versions as $version => $capacity) {
                $matrix = $encoder->invoke(null, str_repeat('A', $capacity), $ecc);
                $size = 17 + 4 * $version;
                $this->assertCount($size, $matrix, 'QR '.$ecc.' version '.$version.' matrix dimensions');
                $this->assertSame($size, count($matrix[0]));

                $formatBits = 0;
                for ($i = 0; $i <= 5; $i++) $formatBits |= ((int) $matrix[$i][8]) << $i;
                $formatBits |= ((int) $matrix[7][8]) << 6;
                $formatBits |= ((int) $matrix[8][8]) << 7;
                $formatBits |= ((int) $matrix[8][7]) << 8;
                for ($i = 9; $i < 15; $i++) $formatBits |= ((int) $matrix[8][14 - $i]) << $i;
                $secondFormatBits = 0;
                for ($i = 0; $i < 8; $i++) $secondFormatBits |= ((int) $matrix[8][$size - 1 - $i]) << $i;
                for ($i = 8; $i < 15; $i++) $secondFormatBits |= ((int) $matrix[$size - 15 + $i][8]) << $i;
                $this->assertSame($formatBits, $secondFormatBits, 'Duplicated format information '.$ecc.' version '.$version);
                $formatData = (($formatBits ^ 0x5412) >> 10) & 0x1F;
                $this->assertSame($ecc === 'H' ? 2 : 3, $formatData >> 3, 'QR version '.$version.' must encode ECC '.$ecc);
            }
        }

        $this->assertCount(65, $encoder->invoke(null, str_repeat('V', 203), 'Q'), '203-byte payload must fit QR version 12-Q');
        $this->assertCount(65, $encoder->invoke(null, str_repeat('V', 155), 'H'), '155-byte payload must fit QR version 12-H');
        $this->expectException(\InvalidArgumentException::class);
        $encoder->invoke(null, str_repeat('V', 204), 'Q');
    }

    private static function alignmentCenterForVersion(int $version): int
    {
        return [8 => 24, 9 => 26, 10 => 28, 11 => 30, 12 => 32][$version];
    }

    public function test_qr_embeds_school_profile_logo_and_falls_back_when_logo_is_unavailable(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD is required for PNG logo overlay assertions.');
        }

        Storage::fake('public');
        $logo = imagecreatetruecolor(48, 48);
        $green = imagecolorallocate($logo, 20, 180, 70);
        imagefill($logo, 0, 0, $green);
        ob_start();
        imagepng($logo);
        $logoBytes = ob_get_clean();
        imagedestroy($logo);
        Storage::disk('public')->put('school/logo-test.png', $logoBytes);

        $profile = new SchoolProfile();
        $profile->forceFill(['name' => 'Madrasah Logo Uji', 'logo_path' => 'school/logo-test.png']);
        $profile->save();

        $url = 'https://madrasah.sch.id/v/'.str_repeat('a', 32).'.'.str_repeat('b', 16);
        $dataUri = DocumentVerificationQr::dataUri($url);
        $this->assertStringStartsWith('data:image/png;base64,', $dataUri);
        $png = imagecreatefromstring(base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true));
        $this->assertNotFalse($png);
        $matrix = (new \ReflectionMethod(DocumentVerificationQr::class, 'encode'))->invoke(null, $url, 'Q');
        $matrixSize = count($matrix);
        $moduleSize = max(6, (int) floor(320 / $matrixSize));
        $expectedCanvasSize = ($matrixSize + 8) * $moduleSize;
        $this->assertSame($expectedCanvasSize, imagesx($png));
        $this->assertSame($expectedCanvasSize, imagesy($png));
        $centerPoint = intdiv($expectedCanvasSize, 2);
        $center = imagecolorsforindex($png, imagecolorat($png, $centerPoint, $centerPoint));
        $this->assertGreaterThan($center['red'], $center['green']);
        $this->assertGreaterThan($center['blue'], $center['green']);
        $this->assertGreaterThan(100, $center['green']);

        $boxSize = (int) round($expectedCanvasSize * 0.18);
        $boxLeft = intdiv($expectedCanvasSize, 2) - intdiv($boxSize, 2);
        $border = imagecolorsforindex($png, imagecolorat($png, $boxLeft, intdiv($expectedCanvasSize, 2)));
        $this->assertSame([203, 213, 225], [$border['red'], $border['green'], $border['blue']], 'Logo box must use #CBD5E1 border.');
        $white = imagecolorsforindex($png, imagecolorat($png, $boxLeft + 1, intdiv($expectedCanvasSize, 2) - 1));
        $this->assertSame([255, 255, 255], [$white['red'], $white['green'], $white['blue']], 'Logo box background must be white.');

        $greenBounds = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
        for ($y = 0; $y < $expectedCanvasSize; $y++) {
            for ($x = 0; $x < $expectedCanvasSize; $x++) {
                $pixel = imagecolorsforindex($png, imagecolorat($png, $x, $y));
                if ($pixel['green'] > 150 && $pixel['red'] < 80 && $pixel['blue'] < 100) {
                    $greenBounds = [min($greenBounds[0], $x), min($greenBounds[1], $y), max($greenBounds[2], $x), max($greenBounds[3], $y)];
                }
            }
        }
        $this->assertSame((int) round($expectedCanvasSize * 0.15), $greenBounds[2] - $greenBounds[0] + 1, 'Logo width must be 15% of QR width.');
        $this->assertSame((int) round($expectedCanvasSize * 0.15), $greenBounds[3] - $greenBounds[1] + 1, 'Logo height must preserve square aspect ratio.');
        imagedestroy($png);

        $profile->forceFill(['logo_path' => 'school/missing-logo.png'])->save();
        $fallback = DocumentVerificationQr::dataUri($url);
        $this->assertStringStartsWith('data:image/png;base64,', $fallback);
        $fallbackPng = imagecreatefromstring(base64_decode(substr($fallback, strlen('data:image/png;base64,')), true));
        $this->assertNotFalse($fallbackPng);
        $this->assertSame($expectedCanvasSize, imagesx($fallbackPng));
        imagedestroy($fallbackPng);
    }

    public function test_public_verification_pages_render_madrasah_logo_when_available_and_fail_safely_without_it(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        Storage::fake('public');
        $logoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p3sAAAAASUVORK5CYII=', true);
        $this->assertIsString($logoBytes);
        Storage::disk('public')->put('school/public-logo.png', $logoBytes);

        $profile = new SchoolProfile();
        $profile->forceFill(['name' => 'Madrasah Logo Publik', 'logo_path' => 'school/public-logo.png']);
        $profile->save();

        $url = DocumentVerificationQr::signUrl(['document_type' => 'Laporan Uji']);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->get('/v/'.$token)->assertOk()
            ->assertSee('alt="Logo Madrasah"', false)
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('Madrasah Logo Publik');

        $pdf = "%PDF-1.4\nlogo verification test\n%%EOF";
        $this->post('/v/'.$token.'/verify-pdf', [
            'document' => UploadedFile::fake()->createWithContent('original.pdf', $pdf),
        ])->assertOk()->assertSee('alt="Logo Madrasah"', false)
            ->assertSee('data:image/png;base64,', false);

        $profile->forceFill(['logo_path' => null])->save();
        $withoutLogoUrl = DocumentVerificationQr::signUrl(['document_type' => 'Laporan Tanpa Logo']);
        $withoutLogoToken = basename((string) parse_url($withoutLogoUrl, PHP_URL_PATH));
        $this->get('/v/'.$withoutLogoToken)->assertOk()
            ->assertDontSee('alt="Logo Madrasah"', false);
    }

    public function test_public_pdf_authenticity_validation_matches_original_bytes_and_rejects_modified_or_forged_uploads(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        $url = DocumentVerificationQr::signUrl(['document_type' => 'Laporan Uji']);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        [$id] = explode('.', $token, 2);
        $originalPdf = "%PDF-1.4\noriginal document bytes\n%%EOF";
        $sha256 = DocumentVerificationQr::attachPdfSha256([$id], $originalPdf);
        $archive = json_decode(Storage::disk('local')->get("qr-verifications/{$id}.json"), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame($sha256, $archive['pdf_sha256']);
        $this->assertSame(strlen($originalPdf), $archive['pdf_size']);

        $this->post('/v/'.$token.'/verify-pdf', [
            'document' => UploadedFile::fake()->createWithContent('original.pdf', $originalPdf),
        ])->assertOk()->assertSee('NASKAH ASLI &amp; TERVERIFIKASI', false);

        $modifiedPdf = substr($originalPdf, 0, -1).'X';
        $this->post('/v/'.$token.'/verify-pdf', [
            'document' => UploadedFile::fake()->createWithContent('modified.pdf', $modifiedPdf),
        ])->assertOk()->assertSee('NASKAH TIDAK COCOK / TELAH DIMODIFIKASI');

        $forged = ($id[0] === 'a' ? 'b' : 'a').substr($id, 1).'.'.substr($token, 11);
        $this->post('/v/'.$forged.'/verify-pdf', [
            'document' => UploadedFile::fake()->createWithContent('forged.pdf', $originalPdf),
        ])->assertForbidden();
    }


    public function test_public_verification_pages_render_responsive_layout_for_school_names_and_pdf_results(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
        $schoolName = 'Madrasah Ibtidaiyah Negeri Contoh Nama Madrasah Panjang';
        $profile = new SchoolProfile();
        $profile->forceFill(['name' => $schoolName]);
        $profile->save();

        $url = DocumentVerificationQr::signUrl(['document_type' => 'Laporan Uji']);
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        $this->get('/v/'.$token)->assertOk()
            ->assertSee($schoolName)
            ->assertSee('overflow-wrap:anywhere', false)
            ->assertSee('hyphens:auto', false)
            ->assertSee('@media(max-width:560px)', false);

        $this->post('/v/'.$token.'/verify-pdf', [
            'document' => UploadedFile::fake()->createWithContent('original.pdf', "%PDF-1.4\nresponsive layout test\n%%EOF"),
        ])->assertOk()
            ->assertSee($schoolName)
            ->assertSee('class="result-card"', false)
            ->assertSee('class="result-status"', false)
            ->assertSee('class="back-link"', false)
            ->assertSee('@media(max-width:560px)', false);
    }

}
