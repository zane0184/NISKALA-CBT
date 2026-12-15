<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class PreviewBladeCompilationTest extends TestCase
{
    public function test_preview_blade_templates_compile_to_valid_php_without_answer_key_fields(): void
    {
        $templates = [
            resource_path('views/teacher/exams/preview.blade.php'),
            resource_path('views/livewire/teacher/exam-preview.blade.php'),
        ];

        foreach ($templates as $template) {
            $this->assertFileExists($template);

            $source = file_get_contents($template);
            $this->assertIsString($source);
            $this->assertDoesNotMatchRegularExpression(
                '/(?:is_correct|correct_answer|answer_key|score_weight)/i',
                $source,
                'Preview must not expose answer-key or scoring internals: ' . $template
            );

            $compiled = app('blade.compiler')->compileString($source);
            $temporaryFile = tempnam(sys_get_temp_dir(), 'cbt-preview-blade-');
            $this->assertNotFalse($temporaryFile);

            try {
                file_put_contents($temporaryFile, $compiled);
                $process = new Process([PHP_BINARY, '-l', $temporaryFile]);
                $process->run();

                $this->assertTrue(
                    $process->isSuccessful(),
                    "Compiled Blade PHP is invalid for {$template}:\n"
                    . $process->getOutput()
                    . $process->getErrorOutput()
                );
            } finally {
                if (is_string($temporaryFile) && is_file($temporaryFile)) {
                    unlink($temporaryFile);
                }
            }
        }
    }
}
