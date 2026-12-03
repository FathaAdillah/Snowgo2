<?php

namespace Tests;

use Database\Seeders\OperationalDefaultsSeeder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /** Restore the reference rows created by migrations after DatabaseTruncation. */
    protected string $seeder = OperationalDefaultsSeeder::class;

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        // Check the live connection before Laravel sets up migration/truncation traits.
        if (! $app->environment('testing') || $app['db']->connection()->getDriverName() !== 'pgsql'
            || $app['db']->connection()->selectOne('select current_database() as name', [], false)->name !== 'snowego_test') {
            throw new LogicException('Refusing to run Laravel tests outside the disposable snowego_test database.');
        }

        return $app;
    }
}
