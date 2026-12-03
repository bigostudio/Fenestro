<?php

namespace Tests\Feature;

use Illuminate\Foundation\Console\ServeCommand;
use Tests\TestCase;

/**
 * `php artisan serve` starts PHP with only a few environment variables. Without the temp-folder variables PHP on
 * Windows cannot create the temporary file of an upload, so every employee photo upload failed (2026-11-19).
 */
class ServeUploadEnvironmentTest extends TestCase
{
    public function test_the_serve_command_passes_the_temp_folder_variables_through(): void
    {
        foreach (['TEMP', 'TMP', 'TMPDIR', 'USERPROFILE'] as $var) {
            $this->assertContains($var, ServeCommand::$passthroughVariables, $var);
        }
        $this->assertSame(count(ServeCommand::$passthroughVariables), count(array_unique(ServeCommand::$passthroughVariables)));
    }
}
