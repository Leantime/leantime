<?php

namespace Unit\app\Core\Configuration;

use Unit\TestCase;

/**
 * LEAN_DB_DISABLE_PREPARES turns off prepared statements on PostgreSQL, for connection poolers that
 * can't keep them. Without it, nothing changes.
 */
class PostgresPreparesOptionTest extends TestCase
{
    /** PDO's number for "disable prepares", in every PHP version. */
    private const DISABLE_PREPARES = 1000;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('The option only exists with PHP\'s PostgreSQL driver.');
        }
    }

    /**
     * The PostgreSQL options for one value of the setting. A value from outside, such as one exported
     * in the shell, is put aside while the config loads.
     *
     * @return array<int, mixed>
     */
    private function pgsqlOptions(?string $setting): array
    {
        $name = 'LEAN_DB_DISABLE_PREPARES';
        $before = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        $set = function (string|false $process, ?string $env, ?string $server) use ($name): void {
            putenv($process === false ? $name : "$name=$process");
            unset($_ENV[$name], $_SERVER[$name]);
            $_ENV += array_filter([$name => $env], 'is_string');
            $_SERVER += array_filter([$name => $server], 'is_string');
        };

        try {
            $set($setting ?? false, $setting, $setting);

            return (require APP_ROOT.'/app/Core/Configuration/laravelConfig.php')['database']['connections']['pgsql']['options'];
        } finally {
            $set(...$before);
        }
    }

    public function test_prepared_statements_stay_on_by_default(): void
    {
        foreach ([null, '', 'false', 'off', 'no', '0'] as $setting) {
            $this->assertArrayNotHasKey(self::DISABLE_PREPARES, $this->pgsqlOptions($setting), var_export($setting, true));
        }
    }

    public function test_the_setting_turns_them_off_and_keeps_the_other_options(): void
    {
        foreach (['true', 'on', '1'] as $setting) {
            $options = $this->pgsqlOptions($setting);

            $this->assertTrue($options[self::DISABLE_PREPARES], $setting);
            $this->assertArrayHasKey(\PDO::ATTR_TIMEOUT, $options);
        }
    }
}
