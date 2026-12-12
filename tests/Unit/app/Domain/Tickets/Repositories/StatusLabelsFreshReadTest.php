<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * getStateLabels(fresh: true) reads the stored statuses even when the cache holds an older list,
 * so writers inside withStatusLabelsLock() never build on a list a reader put back in the cache.
 */
class StatusLabelsFreshReadTest extends TestCase
{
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
}
