<?php

namespace Tests;

use App\Support\Admins;
use App\Support\Settings;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Each test starts with a fresh database, so drop values remembered from the last one
        Settings::flush();
        \App\Services\Push\WebPush::forget();
        Admins::forget();
    }
}
