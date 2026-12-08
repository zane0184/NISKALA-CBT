<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class StudentExamMobileUxMarkupTest extends TestCase
{
    public function test_student_portal_main_has_symmetric_mobile_content_gutters(): void
    {
        $source = file_get_contents(resource_path('views/layouts/student.blade.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString('.student-main{', $source);
        $this->assertStringContainsString('padding:0 1rem calc(5.6rem + env(safe-area-inset-bottom))', $source);
        $this->assertStringContainsString('width:100%', $source);
        $this->assertStringContainsString('overflow-x:hidden', $source);
        $this->assertStringContainsString('.student-main>*{max-width:100%;min-width:0;margin-left:0;margin-right:0}', $source);
    }

    public function test_student_exam_view_compiles_and_contains_mobile_exam_controls(): void
    {
        $viewPath = resource_path('views/student/exams/show.blade.php');
        $source = file_get_contents($viewPath);

        $this->assertIsString($source);
        $this->assertNotSame('', $source);
        $compiled = Blade::compileString($source);

        $this->assertStringContainsString('data-font-scale="normal" aria-pressed="true">A-', $source);
        $this->assertStringContainsString('data-font-scale="large" aria-pressed="false">A</button>', $source);
        $this->assertStringContainsString('data-font-scale="xlarge" aria-pressed="false">A+', $source);
        $this->assertStringContainsString('niskala_exam_font_scale', $source);
        $this->assertStringContainsString('exam-mobile-actionbar', $source);
        $this->assertStringContainsString('position:fixed', $source);
        $this->assertStringContainsString('id="doubt-button"', $source);
        $this->assertStringContainsString('Petunjuk Persiapan Ujian', $source);
        $this->assertStringContainsString('Langkah 1 (Internet Aktif)', $source);
        $this->assertStringContainsString('Langkah 2 (Aktifkan Mode Pesawat)', $source);
        $this->assertStringContainsString('Langkah 3 (Kirim Jawaban)', $source);
        $this->assertStringContainsString('Pastikan koneksi internet aktif dan stabil selama ujian berlangsung', $source);
        $this->assertStringContainsString('navigator.onLine', $source);
        $this->assertStringContainsString('readSemiOnlineBundle', $source);
        $this->assertStringContainsString('restoreOfflineBundle', $source);
        $this->assertStringContainsString('integrityHash', $source);
        $this->assertStringContainsString('X-CBT-OFFLINE-RECOVERY', $source);
        $this->assertStringContainsString('Perangkat masih dalam Mode Pesawat / Offline. Matikan Mode Pesawat terlebih dahulu agar jawaban tersimpan ke server, lalu tekan Kumpulkan kembali.', $source);
        $this->assertStringContainsString('Sesi login telah kedaluwarsa. Jawaban dan paket ujian tetap tersimpan di IndexedDB.', $source);
        $this->assertStringContainsString("window.addEventListener('online'", $source);
        $this->assertStringContainsString("window.addEventListener('offline'", $source);
        $this->assertStringContainsString('Gagal terhubung ke server (perangkat dalam Mode Pesawat / tidak ada internet)', $source);
        $this->assertStringContainsString('Sesi login Anda telah berakhir. Silakan login kembali untuk memulai ujian.', $source);
        $this->assertStringContainsString("credentials: 'same-origin'", $source);
        $this->assertStringContainsString("'X-CSRF-TOKEN': csrf", $source);
        $this->assertStringContainsString('id="exam-image-lightbox"', $source);
        $this->assertStringContainsString('#question-stem img, #question-input img', $source);
        $this->assertNotSame('', $compiled);
    }
}
