<?php

namespace Unit\app\Core\Configuration;

use Illuminate\Support\Env;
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

    protected function tearDown(): void
    {
        Env::getRepository()->clear('LEAN_DB_DISABLE_PREPARES');

        parent::tearDown();
    }

    /**
     * @return array<int, mixed>
     */
    private function pgsqlOptions(?string $setting): array
    {
        if ($setting !== null) {
            Env::getRepository()->set('LEAN_DB_DISABLE_PREPARES', $setting);
        }

        return (require APP_ROOT.'/app/Core/Configuration/laravelConfig.php')['database']['connections']['pgsql']['options'];
    }

    public function test_prepared_statements_stay_on_by_default(): void
    {
        $this->assertArrayNotHasKey(self::DISABLE_PREPARES, $this->pgsqlOptions(null));
        $this->assertArrayNotHasKey(self::DISABLE_PREPARES, $this->pgsqlOptions('false'));
    }

    public function test_the_setting_turns_them_off_and_keeps_the_other_options(): void
    {
        $options = $this->pgsqlOptions('true');

        $this->assertTrue($options[self::DISABLE_PREPARES]);
        $this->assertArrayHasKey(\PDO::ATTR_TIMEOUT, $options);
    }
}
