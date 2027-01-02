<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\SettingCache;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * getStateLabels(fresh: true) reads the stored statuses even when the cache holds an older list,
 * so writers inside withStatusLabelsLock() never build on a list a reader put back in the cache.
 */
final class StatusLabelsFreshReadTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_fresh_read_skips_the_cache(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_settings (key TEXT PRIMARY KEY, value TEXT)');
        $stored = [
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            5 => ['name' => 'Awarded', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 2],
        ];
        $connection->table('zp_settings')->insert(['key' => 'projectsettings.12.ticketlabels', 'value' => serialize($stored)]);

        $tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($tickets, $connection);

        $older = [3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1]];
        Cache::put('projectsettings.12.ticketlabels', $older, 60);

        $this->assertArrayNotHasKey(5, $tickets->getStateLabels(12), 'a normal read uses the cache');

        $fresh = $tickets->getStateLabels(12, fresh: true);
        $this->assertSame('Awarded', $fresh[5]['name'], 'a fresh read gets what is stored');
        $this->assertArrayHasKey(-1, $fresh, 'Archived is always there');

        Cache::forget('projectsettings.12.ticketlabels');
    }

    /**
     * My To-Dos asks for the statuses of every project of the person, more than once. Each read is
     * a file or a trip to Redis.
     */
    public function test_a_cached_list_is_read_once_per_call(): void
    {
        $cache = new class(new ArrayStore) extends CacheRepository
        {
            public int $reads = 0;

            public function get($key, $default = null): mixed
            {
                $this->reads++;

                return parent::get($key, $default);
            }
        };
        $cache->put('projectsettings.12.ticketlabels', [3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1]], 60);

        $original = Cache::getFacadeRoot();
        Cache::swap($cache);
        try {
            $labels = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor()->getStateLabels(12);
        } finally {
            Cache::swap($original);
        }

        $this->assertSame('New', $labels[3]['name']);
        $this->assertSame(1, $cache->reads);
    }

    /**
     * saveStateLabels() is where adding, renaming and the settings form write a project's
     * statuses: it stores the list through the settings repository and drops the cached copy, so
     * the next read sees it, including readers that go through the settings cache.
     */
    public function test_saving_stores_the_list_and_drops_the_cached_copy(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_settings (key TEXT PRIMARY KEY, value TEXT)');
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY)');

        $settings = new SettingRepository($this->make(DbCore::class, ['getConnection' => fn (): SQLiteConnection => $connection]), new SettingCache);
        $tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($tickets, $connection);
        (new \ReflectionProperty(Tickets::class, 'settingsRepo'))->setValue($tickets, $settings);

        // A reader such as duplicateProject() has the old list in the settings cache.
        $connection->table('zp_settings')->insert(['key' => 'projectsettings.12.ticketlabels', 'value' => serialize([3 => ['name' => 'Old']])]);
        $this->assertSame('Old', unserialize($settings->getSetting('projectsettings.12.ticketlabels'))[3]['name']);

        Cache::put('projectsettings.12.ticketlabels', ['stale'], 60);
        $labels = [3 => ['name' => 'Submitted', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1]];

        $this->assertTrue($tickets->saveStateLabels(12, $labels));
        $this->assertFalse(Cache::has('projectsettings.12.ticketlabels'));
        $this->assertSame('Submitted', $tickets->getStateLabels(12)[3]['name']);

        $labels[3]['name'] = 'Applied';
        $tickets->saveStateLabels(12, $labels);
        $this->assertSame(1, $connection->table('zp_settings')->count(), 'saving again updates the one row');
        $this->assertSame('Applied', $tickets->getStateLabels(12, fresh: true)[3]['name']);
        $this->assertSame('Applied', unserialize($settings->getSetting('projectsettings.12.ticketlabels'))[3]['name'], 'the settings cache other readers use has the new list');
        Cache::forget('setting:projectsettings.12.ticketlabels');
        Cache::forget('setting:isInstalled');

        Cache::forget('projectsettings.12.ticketlabels');
    }
}
