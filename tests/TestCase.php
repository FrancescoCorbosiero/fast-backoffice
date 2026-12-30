<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Boots the application again with an environment variable at this
     * value, for what is decided at boot: routes, the panel, the jobs.
     */
    public function bootWith(string $variable, string $value): void
    {
        $_ENV[$variable] = $value;
        putenv("{$variable}={$value}");
        $this->refreshApplication();

        if (in_array(RefreshDatabase::class, class_uses_recursive($this), true) && method_exists($this, 'refreshDatabase')) {
            $this->refreshDatabase();
        }
    }
}
