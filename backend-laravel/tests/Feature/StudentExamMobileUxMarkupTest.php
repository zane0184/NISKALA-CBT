<?php

namespace Tests\\Feature;

use Illuminate\\Support\\Facades\\Blade;
use Tests\\TestCase;

class StudentExamMobileUxMarkupTest extends TestCase
{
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
        $this->assertStringContainsString('id="exam-image-lightbox"', $source);
        $this->assertStringContainsString('#question-stem img, #question-input img', $source);
        $this->assertNotSame('', $compiled);
    }
}
