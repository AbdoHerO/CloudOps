<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Pages reference the built assets (Vite manifest); tests render them without a build.
        $this->withoutVite();
    }
}
