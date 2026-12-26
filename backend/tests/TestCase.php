<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        $isInMemorySqlite = $connection === 'sqlite' && $database === ':memory:';
        $isNamedTestDb = $database !== '' && str_contains(strtolower($database), 'test');

        if (!$isInMemorySqlite && !$isNamedTestDb) {
            throw new RuntimeException(
                "Aborting tests: unsafe database configured (connection={$connection}, database={$database}). " .
                "Tests may only run against sqlite :memory: or a dedicated test database."
            );
        }
    }
}
