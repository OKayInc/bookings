<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TestDatabaseSafetyTest extends TestCase
{
    #[DataProvider('unsafeConnections')]
    public function test_unsafe_database_is_rejected_before_refresh_database(string $driver, string $database): void
    {
        $harness = $this->harness($driver, $database);

        try {
            try {
                $harness->bootForSafetyCheck();
                $this->fail('An unsafe connection was accepted.');
            } catch (LogicException $exception) {
                $this->assertFalse($harness->databaseRefreshed);
                $this->assertMatchesRegularExpression('/MariaDB|Refusing to run destructive tests/', $exception->getMessage());
            }
        } finally {
            $harness->closeSafetyCheck();
        }
    }

    public static function unsafeConnections(): array
    {
        return [
            'production name' => ['mariadb', 'appointment'],
            'wrong driver' => ['sqlite', 'appointment_testing'],
        ];
    }

    public function test_dedicated_mariadb_database_can_reach_refresh_database(): void
    {
        $harness = $this->harness('mariadb', 'appointment_testing');
        try {
            $harness->bootForSafetyCheck();
            $this->assertTrue($harness->databaseRefreshed);
        } finally {
            $harness->closeSafetyCheck();
        }
    }

    private function harness(string $driver, string $database): \Tests\TestCase
    {
        $harness = new class('testSafetyHarness') extends \Tests\TestCase
        {
            use RefreshDatabase;

            public string $driver;

            public string $database;

            public bool $databaseRefreshed = false;

            public function createApplication()
            {
                $app = parent::createApplication();
                $app['config']->set('database.default', 'safety_check');
                $app['config']->set('database.connections.safety_check', [
                    'driver' => $this->driver, 'database' => $this->database,
                ]);

                return $app;
            }

            // A sentinel replaces actual DDL: this test never connects to a database.
            public function refreshDatabase()
            {
                $this->databaseRefreshed = true;
            }

            public function bootForSafetyCheck(): void
            {
                $this->setUp();
            }

            public function closeSafetyCheck(): void
            {
                $this->tearDown();
            }
        };
        $harness->driver = $driver;
        $harness->database = $database;

        return $harness;
    }
}
