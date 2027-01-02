<?php

namespace Unit\app\Domain\Setting\Services;

use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Files\Contracts\FileManagerInterface;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeaRepository;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Setting\Services\SettingCache;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * getCompanyId(): the install ID never changes once it is stored. The settings cache can hold an
 * outdated "not set" and a database error looks like a missing row to getSetting(), so only a
 * database that answers "no such row" may lead to a new ID.
 *
 * Runs the real repository on in-memory SQLite, with an array for the cache store.
 */
final class InstallIdTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const KEY = SettingRepository::INSTALL_ID;

    private const STORED_ID = '4b0f4e0c-5a53-4c8a-9d53-0d4f7d1f2a11';

    private SqliteStandInForInstalledDatabase $database;

    private SettingCache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new SqliteStandInForInstalledDatabase;
        $this->database->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY)');
        $this->database->statement('CREATE TABLE zp_settings ("key" TEXT PRIMARY KEY, value TEXT)');

        $this->cache = new class extends SettingCache
        {
            /** @var array<string, mixed> */
            public array $entries = ['isInstalled' => true];

            public function get(string $key): mixed
            {
                return $this->entries[$key] ?? null;
            }

            public function set(string $key, mixed $value): void
            {
                $this->entries[$key] = $value;
            }

            public function forget(string $key): void
            {
                unset($this->entries[$key]);
            }
        };
    }

    private function repository(): SettingRepository
    {
        return new SettingRepository($this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database]), $this->cache);
    }

    private function settings(?SettingRepository $repository = null): SettingService
    {
        return new SettingService(
            $repository ?? $this->repository(),
            $this->makeEmpty(FileManagerInterface::class),
            $this->make(TicketRepository::class),
            $this->make(IdeaRepository::class),
            $this->make(ProjectRepository::class),
            $this->make(ClientRepository::class),
        );
    }

    private function store(string $id): void
    {
        $this->database->table('zp_settings')->insert(['key' => self::KEY, 'value' => $id]);
    }

    /** @return array<int, string> every stored install ID */
    private function storedIds(): array
    {
        return $this->database->table('zp_settings')->where('key', self::KEY)->pluck('value')->all();
    }

    public function test_an_outdated_not_set_in_the_cache_keeps_the_stored_id(): void
    {
        $this->store(self::STORED_ID);
        $this->cache->set(self::KEY, false);

        $this->assertSame(self::STORED_ID, $this->settings()->getCompanyId());
        $this->assertSame([self::STORED_ID], $this->storedIds());
        $this->assertSame(self::STORED_ID, $this->cache->entries[self::KEY], 'the cache is corrected');
    }

    public function test_without_a_stored_id_one_is_created_and_kept(): void
    {
        $id = $this->settings()->getCompanyId();

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $id);
        $this->assertSame([$id], $this->storedIds());

        unset($this->cache->entries[self::KEY]);
        $this->assertSame($id, $this->settings()->getCompanyId());
    }

    public function test_an_id_another_process_stores_first_wins(): void
    {
        // The other process stores its ID between this one's "no such row" and its insert.
        $repository = $this->construct(SettingRepository::class, [
            $this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database]),
            $this->cache,
        ], [
            'getSetting' => function (): bool {
                return false;
            },
            'addSettingIfAbsent' => function (string $key, string $value): bool {
                $this->store(self::STORED_ID);

                return $this->repository()->addSettingIfAbsent($key, $value);
            },
        ]);

        $this->assertSame(self::STORED_ID, $this->settings($repository)->getCompanyId());
        $this->assertSame([self::STORED_ID], $this->storedIds());
    }

    public function test_a_database_error_creates_and_saves_nothing(): void
    {
        $this->store(self::STORED_ID);
        $this->database->statement('ALTER TABLE zp_settings RENAME TO zp_settings_away');

        $this->assertNull($this->settings()->getCompanyId());
        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries, 'neither an ID nor "not set" is cached');

        // The database answers again: the same ID as before.
        $this->database->statement('ALTER TABLE zp_settings_away RENAME TO zp_settings');
        $this->assertSame(self::STORED_ID, $this->settings()->getCompanyId());
        $this->assertSame([self::STORED_ID], $this->storedIds());
    }

    public function test_not_set_is_never_cached_for_the_install_id(): void
    {
        $repository = $this->repository();

        $this->assertFalse($repository->getSetting(self::KEY));
        $this->assertSame([], $repository->getSettingsForKeys([self::KEY, 'companysettings.language']));

        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries);
        $this->assertFalse($this->cache->entries['companysettings.language'], 'other settings still cache it');
    }
}
