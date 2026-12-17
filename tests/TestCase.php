<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();

        // RefreshDatabase keeps the fully migrated in-memory connection for the rest of the run, which breaks
        // the many tests that build only their own tables. Start every test from an empty database instead.
        RefreshDatabaseState::$inMemoryConnections = [];
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$lazilyRefreshed = false;

        // Eloquent caches each model's table columns (to drop guarded attributes); tests build different tables.
        (fn () => static::$guardableColumns = [])->bindTo(null, Model::class)();
    }
}
