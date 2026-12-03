<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test runs never write to storage/logs/laravel.log (the "null" channel discards entries). Set here, not in
        // phpunit.xml, because env() turns the string "null" into PHP null. Log::spy() / shouldReceive still work.
        config(['logging.default' => 'null', 'logging.channels.stack.channels' => ['null']]);
    }
}
