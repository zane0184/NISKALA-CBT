<?php

namespace Tests\Feature;

use Tests\TestCase;

class ViewCompiledPathConfigurationTest extends TestCase
{
    public function test_blade_compiled_path_is_configured_for_a_fresh_installation(): void
    {
        $compiledPath = config('view.compiled');

        $this->assertIsString($compiledPath);
        $this->assertNotSame('', trim($compiledPath));
        $this->assertSame(
            storage_path('framework/views'),
            $compiledPath,
            'The default compiled Blade path must remain an absolute storage path.'
        );
        $this->assertDirectoryExists($compiledPath);
    }
}
