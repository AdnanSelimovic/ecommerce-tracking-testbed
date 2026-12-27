<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Tests require an isolated in-memory SQLite connection.');
        }
    }

    protected function migrateDatabases(): void
    {
        // The in-memory database starts empty. Never drop existing tables.
        $this->artisan('migrate')->assertExitCode(0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        // Blade templates use @vite(); tests must not require a built manifest.
        $this->withoutVite();
    }
}
