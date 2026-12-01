<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\ConfigurationUrlParser;
use RuntimeException;

final class TestDatabaseSafety
{
    /** indecs_test, or a session's own copy indecs_test_<lowercase letters and digits> so parallel runs do not collide. */
    public static function isTestDatabaseName(string $name): bool
    {
        return preg_match('/^indecs_test(_[a-z0-9]+)?$/D', $name) === 1;
    }

    public static function assertSafe(string $environment, array $configuration): void
    {
        $resolved = (new ConfigurationUrlParser)->parseConfiguration($configuration);

        if ($environment !== 'testing'
            || ($resolved['driver'] ?? null) !== 'pgsql'
            || ! self::isTestDatabaseName((string) ($resolved['database'] ?? ''))
            || array_intersect(['read', 'write', 'options', 'service', 'connect_via_database', 'connect_via_port'], array_keys($resolved)) !== []
            || ! is_string($resolved['host'] ?? null)
            || preg_match('/[;\s]/', $resolved['host'])
            || ! ctype_digit((string) ($resolved['port'] ?? '5432'))) {
            throw new RuntimeException('Database verification requires testing environment and an unsplit PostgreSQL indecs_test (or indecs_test_<suffix>) connection.');
        }
    }
}
