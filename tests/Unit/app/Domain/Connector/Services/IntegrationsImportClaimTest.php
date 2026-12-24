<?php

namespace Unit\app\Domain\Connector\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixing\PathPrefixedAdapter;
use Leantime\Domain\Connector\Repositories\Integrations as IntegrationsRepo;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;
use Leantime\Domain\Connector\Services\ImportStorage;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewedRows;
use Unit\TestCase;

/**
 * The reviewed import payload can be claimed by one request only.
 */
final class IntegrationsImportClaimTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** Folders of the stand-in remote disks, removed after each test. */
    private array $remoteRoots = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.default'));
    }

    protected function tearDown(): void
    {
        foreach ($this->remoteRoots as $root) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($root);
        }
        parent::tearDown();
    }

    /**
     * The key of the stored rows of a token on the file storage.
     */
    private function key(string $token): string
    {
        return 'imports/reviewed-'.$token.'.json';
    }

    private function service(): Integrations
    {
        return new Integrations($this->make(IntegrationsRepo::class), $this->make(LeantimeEntities::class));
    }

    /**
     * Stores reviewed rows, as the review step does, and returns their token.
     */
    private function storeReviewedRows(): string
    {
        return (new ReviewedRows)->store([['sourceField' => 'Title', 'leantimeField' => 'headline']], [['Title' => 'One']], 'tickets');
    }

    public function test_the_first_claim_gets_the_rows_and_a_later_one_gets_nothing(): void
    {
        $token = $this->storeReviewedRows();
        $this->assertTrue(Storage::disk()->exists($this->key($token)), 'stored on the shared file storage, so the import step finds it on any server');

        $first = $this->service()->claimCachedImportPayload($token);
        $this->assertSame([['Title' => 'One']], $first['values']);
        $this->assertSame('tickets', $first['entity'], 'the import uses the entity that was reviewed');
        $this->assertSame([], Storage::disk()->files('imports'), 'the claim removes the stored rows and leaves no claimed copy behind');
        $this->assertSame($token, session('serImportToken'), 'the claim leaves the session alone: a review another tab stored meanwhile must survive');
        $this->assertSame([], $this->service()->getCachedImportPayload()['values'], 'the token left in the session loads nothing');

        $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values']);
    }

    public function test_a_new_review_replaces_the_stored_rows_once_its_own_are_written(): void
    {
        $first = $this->storeReviewedRows();
        $second = (new ReviewedRows)->store([['sourceField' => 'Title', 'leantimeField' => 'headline']], [['Title' => 'Two']], 'milestones');

        $this->assertNotSame($first, $second);
        $this->assertSame($second, session('serImportToken'), 'the session names the new rows');
        $this->assertFalse(Storage::disk()->exists($this->key($first)), 'the earlier rows are removed after');
        $loaded = (new ReviewedRows)->load();
        $this->assertSame([['Title' => 'Two']], $loaded['values']);
        $this->assertSame('milestones', $loaded['entity']);

        (new ReviewedRows)->forget();
    }

    public function test_a_confirm_that_read_the_rows_before_another_claimed_them_imports_nothing(): void
    {
        // Two Confirms arrive together. Both can read the stored rows before either claims
        // them; the second one must not import what it read once the first has claimed them.
        $token = $this->storeReviewedRows();
        $rows = new class extends ReviewedRows
        {
            /** @var array{values: array, fields: array, entity: string} */
            public array $readEarlier = [];

            public function load(): array
            {
                return $this->readEarlier;
            }
        };
        $rows->readEarlier = (new ReviewedRows)->load();
        $service = new Integrations($this->make(IntegrationsRepo::class), $this->make(LeantimeEntities::class), $rows);

        $this->assertSame([['Title' => 'One']], $service->claimCachedImportPayload($token)['values']);
        // Whatever the first claim noted anywhere else (a cache, say) may be gone meanwhile.
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertSame([], $service->claimCachedImportPayload($token)['values']);
    }

    public function test_rows_without_a_token_are_not_imported(): void
    {
        $this->storeReviewedRows();

        $this->assertSame([], $this->service()->claimCachedImportPayload('')['values']);
    }

    public function test_a_confirm_from_an_older_review_imports_nothing(): void
    {
        // Tab A reviewed first; tab B has reviewed another file since.
        $tokenA = $this->storeReviewedRows();
        $tokenB = $this->storeReviewedRows();

        $this->assertSame([], $this->service()->claimCachedImportPayload($tokenA)['values']);
        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($tokenB)['values'], 'tab B can still confirm its own review');
    }

    public function test_a_claim_keeps_a_review_another_tab_stored_meanwhile(): void
    {
        // Tab A confirms its review while tab B reviews another file. The session is saved by
        // merging the keys a request changed: a claim that cleared the token would clear B's.
        $tokenA = $this->storeReviewedRows();
        $tokenB = (new ReviewedRows)->store([['sourceField' => 'Title', 'leantimeField' => 'headline']], [['Title' => 'Two']], 'tickets');
        Storage::disk()->put($this->key($tokenA), json_encode(['fields' => [['sourceField' => 'Title', 'leantimeField' => 'headline']], 'values' => [['Title' => 'One']]]));

        // A's request read its own token before B stored; the claim only takes A's file.
        $this->assertSame([['Title' => 'One']], (new ReviewedRows)->claim($tokenA)['values']);

        $this->assertFalse(Storage::disk()->exists($this->key($tokenA)));
        $this->assertSame($tokenB, session('serImportToken'));
        $this->assertSame([['Title' => 'Two']], $this->service()->claimCachedImportPayload($tokenB)['values'], 'tab B can still confirm its review');
    }

    public function test_the_rows_come_with_the_entity_of_their_own_review(): void
    {
        // Tab A reviews to-dos, tab B milestones. The session is saved by merging the keys a
        // request changed, so A's token can end up next to B's choices: the entity is in A's file.
        $tokenA = $this->storeReviewedRows();
        (new ReviewedRows)->store([['sourceField' => 'Title', 'leantimeField' => 'headline']], [['Title' => 'Launch']], 'milestones');
        // In one process B's store removed A's file; in two requests it stays. Put it back.
        Storage::disk()->put(
            $this->key($tokenA),
            json_encode(['entity' => 'tickets', 'fields' => [['sourceField' => 'Title', 'leantimeField' => 'headline']], 'values' => [['Title' => 'One']]])
        );
        session(['serImportToken' => $tokenA]);

        $claimed = $this->service()->claimCachedImportPayload($tokenA);

        $this->assertSame('tickets', $claimed['entity'], 'to-dos are imported as to-dos');
        $this->assertSame([['Title' => 'One']], $claimed['values']);
    }

    public function test_on_storage_that_is_not_a_local_folder_the_rows_are_claimed_once(): void
    {
        // S3: no atomic rename, so the claim lock keeps a second Confirm out.
        $root = $this->remoteRoots[] = sys_get_temp_dir().'/lt-remote-'.bin2hex(random_bytes(4));
        $adapter = new PathPrefixedAdapter(new LocalFilesystemAdapter($root), 'bucket');
        Storage::set((string) config('filesystems.default'), new FilesystemAdapter(new Filesystem($adapter), $adapter));
        $token = $this->storeReviewedRows();
        $this->assertFileExists($root.'/bucket/'.$this->key($token));

        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($token)['values']);
        $this->assertFileDoesNotExist($root.'/bucket/'.$this->key($token), 'taken and removed');
        $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values'], 'a later claim gets nothing');
    }

    public function test_a_claim_while_another_claim_of_the_same_rows_runs_gets_nothing(): void
    {
        $token = $this->storeReviewedRows();
        $lock = Cache::lock('import-claim:'.$token, 30);
        $this->assertTrue($lock->get(), 'the other Confirm is claiming them');

        try {
            $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values']);
            $this->assertTrue(Storage::disk()->exists($this->key($token)), 'the rows stay for the claim that holds them');
        } finally {
            $lock->release();
        }

        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($token)['values']);
    }

    public function test_rows_a_claim_cannot_read_go_back_for_the_next_confirm(): void
    {
        $token = $this->storeReviewedRows();
        $unreadable = new class extends ImportStorage
        {
            public function read(string $key): ?string
            {
                return null;
            }
        };

        $this->assertSame([], (new ReviewedRows($unreadable))->claim($token)['values']);
        $this->assertSame([$this->key($token)], Storage::disk()->files('imports'), 'the claimed copy is moved back, not left behind');

        $this->assertSame([['Title' => 'One']], (new ReviewedRows)->claim($token)['values'], 'the next Confirm still gets them');
    }

    public function test_on_storage_that_is_not_a_local_folder_rows_that_cannot_be_removed_are_not_handed_out(): void
    {
        // Rows handed out but still stored could be imported again by the next Confirm.
        $root = $this->remoteRoots[] = sys_get_temp_dir().'/lt-remote-'.bin2hex(random_bytes(4));
        $adapter = new PathPrefixedAdapter(new LocalFilesystemAdapter($root), 'bucket');
        Storage::set((string) config('filesystems.default'), new class(new Filesystem($adapter), $adapter) extends FilesystemAdapter
        {
            public function delete($paths)
            {
                return false;
            }
        });
        $token = $this->storeReviewedRows();

        $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values']);
        $this->assertFileExists($root.'/bucket/'.$this->key($token), 'still stored, and not imported');
    }

    public function test_rows_that_are_not_valid_json_are_removed_by_the_claim(): void
    {
        // They will never parse, so they aren't kept for another try.
        $token = $this->storeReviewedRows();
        Storage::disk()->put($this->key($token), '{not json');

        $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values']);
        $this->assertSame([], Storage::disk()->files('imports'));
    }
}
