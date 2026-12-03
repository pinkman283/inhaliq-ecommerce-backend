<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits(): array
    {
        $this->assertIsolatedTestDatabase();

        return parent::setUpTraits();
    }

    /**
     * Fail-closed guard preventing tests from ever executing against the live
     * 'ecommerce' schema or any non-test database.
     */
    protected function assertIsolatedTestDatabase(): void
    {
        if (!app()->environment('testing')) {
            throw new RuntimeException('ABORTED: Automated tests must run under APP_ENV=testing.');
        }

        $defaultConnection = (string) config('database.default');
        $configuredDb = (string) config("database.connections.{$defaultConnection}.database");

        if ($configuredDb === '' || $configuredDb === 'ecommerce' || !str_contains(strtolower($configuredDb), 'test')) {
            throw new RuntimeException(
                "ABORTED: Refusing to run tests against non-isolated database '{$configuredDb}' on connection '{$defaultConnection}'."
            );
        }

        $actualDb = DB::connection($defaultConnection)->getDatabaseName();
        if ($actualDb !== $configuredDb || $actualDb === 'ecommerce') {
            throw new RuntimeException(
                "ABORTED: Active database connection resolved to '{$actualDb}', expected '{$configuredDb}'."
            );
        }

        try {
            $scalarDb = DB::connection($defaultConnection)->selectOne('SELECT DATABASE() AS db');
            $liveSchema = (string) ($scalarDb->db ?? '');
            if ($liveSchema !== '' && ($liveSchema === 'ecommerce' || $liveSchema !== $configuredDb)) {
                throw new RuntimeException(
                    "ABORTED: MySQL SELECT DATABASE() returned '{$liveSchema}', expected '{$configuredDb}'."
                );
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable) {
            // Ignore only on drivers where DATABASE() is unsupported (e.g. sqlite)
        }
    }
}
