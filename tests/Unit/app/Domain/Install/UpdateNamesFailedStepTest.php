<?php

namespace Unit\app\Domain\Install;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Domain\Install\Repositories\Install;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Setting\Services\SettingCache;
use Unit\TestCase;

/**
 * A database update that fails says at which step it stopped and how many steps before it are
 * done, so the update page can name it. The reason goes to the log, also when a step crashes.
 */
final class UpdateNamesFailedStepTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.installation' => ['driver' => 'array']]);

        $this->app->instance(SettingCache::class, $this->make(SettingCache::class, ['forget' => null]));
        $this->app->instance(SettingService::class, $this->make(SettingService::class, ['saveSetting' => true]));
    }

    /**
     * An installer for an empty database at 3.5.37, whose step 3.5.40 does $lastStep.
     */
    private function installer(\Closure $lastStep): Install
    {
        $this->app->instance(SettingRepository::class, $this->make(SettingRepository::class, [
            'getSetting' => fn (string $key): string|bool => $key === 'db-version' ? '3.5.37' : false,
        ]));

        $class = new class extends Install
        {
            public \Closure $lastStep;

            public function __construct() {}

            public function update_sql_30540(): bool|array
            {
                return ($this->lastStep)();
            }
        };
        $class->lastStep = $lastStep;

        $settings = new AppSettings;
        $settings->dbVersion = '3.5.40';
        foreach (['connection' => new SqliteStandInForInstalledDatabase, 'config' => app('config'), 'settings' => $settings] as $property => $value) {
            (new \ReflectionProperty(Install::class, $property))->setValue($class, $value);
        }

        return $class;
    }

    public function test_it_names_the_step_that_returned_an_error(): void
    {
        $installer = $this->installer(fn (): array => ['Migration 30540 failed: Unknown column']);

        $this->assertSame(['Migration 30540 failed: Unknown column'], $installer->updateDB());
        $this->assertSame(['version' => '3.5.40', 'finished' => 2], $installer->getFailedUpdateStep());
    }

    public function test_it_names_the_step_that_crashed_and_logs_why(): void
    {
        $logged = [];
        Log::shouldReceive('info')->andReturnNull();
        Log::shouldReceive('error')->andReturnUsing(function ($message) use (&$logged): void {
            $logged[] = (string) $message;
        });

        $installer = $this->installer(fn (): never => throw new \TypeError('null given'));

        $this->assertIsArray($installer->updateDB());
        $this->assertSame(['version' => '3.5.40', 'finished' => 2], $installer->getFailedUpdateStep());
        $this->assertContains('The database update stopped at step 3.5.40: null given', $logged);
    }

    public function test_an_update_that_works_names_no_step(): void
    {
        $installer = $this->installer(fn (): bool => true);

        $this->assertTrue($installer->updateDB());
        $this->assertNull($installer->getFailedUpdateStep());
    }
}
