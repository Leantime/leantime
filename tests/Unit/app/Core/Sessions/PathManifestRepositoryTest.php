<?php

namespace Unit\app\Core\Sessions;

use Illuminate\Filesystem\Filesystem;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Files\CompiledPhp;
use Leantime\Core\Sessions\PathManifestRepository;
use Unit\TestCase;

/**
 * The viewPaths / composerPaths manifests never expire on their own, and which plugins they include
 * depends on the Leantime version. A manifest written by another version must be rebuilt, or a
 * plugin that becomes compatible after an update stays without its views or composer data.
 */
final class PathManifestRepositoryTest extends TestCase
{
    private string $manifestDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manifestDirectory = sys_get_temp_dir().'/lt-manifest-'.getmypid().'-'.uniqid();
        mkdir($this->manifestDirectory);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->manifestDirectory);

        parent::tearDown();
    }

    private function repository(string $leantimeVersion): PathManifestRepository
    {
        $appSettings = new AppSettings;
        $appSettings->appVersion = $leantimeVersion;

        $repository = new PathManifestRepository(app(), new CompiledPhp, $appSettings);
        (fn (string $path): string => $this->manifestPath = $path)->call($repository, $this->manifestDirectory);

        return $repository;
    }

    public function test_a_manifest_is_read_back_by_the_version_that_wrote_it(): void
    {
        $this->repository('3.13.2')->writeManifest('composerPaths', ['App', 'FieldComposer']);

        $this->assertSame(['when' => [], 'App', 'FieldComposer'], $this->repository('3.13.2')->loadManifest('composerPaths'));
    }

    public function test_a_manifest_from_another_version_counts_as_missing(): void
    {
        $this->repository('3.12.0')->writeManifest('composerPaths', ['App']);

        $this->assertNull($this->repository('3.13.2')->loadManifest('composerPaths'));
    }

    public function test_a_manifest_without_a_version_counts_as_missing(): void
    {
        // Written before manifests were stamped.
        file_put_contents($this->manifestDirectory.'/viewPaths.php', '<?php return '.var_export(['viewPaths' => ['tickets' => '/x']], true).';');

        $this->assertNull($this->repository('3.13.2')->loadManifest('viewPaths'));
    }

    public function test_no_manifest_file_is_missing(): void
    {
        $this->assertNull($this->repository('3.13.2')->loadManifest('viewPaths'));
    }

    /** For example after copying an install to another server. It is written once more, not read twice on every request. */
    public function test_a_manifest_whose_file_time_does_not_match_counts_as_missing(): void
    {
        $repository = $this->repository('3.13.2');
        $repository->writeManifest('viewPaths', ['tickets' => '/x']);
        touch($this->manifestDirectory.'/viewPaths.php', time() - 500);
        clearstatcache();

        $this->assertNull($repository->loadManifest('viewPaths'));

        $repository->writeManifest('viewPaths', ['tickets' => '/x']);

        $this->assertSame(['when' => [], 'tickets' => '/x'], $repository->loadManifest('viewPaths'));
    }

    public function test_a_manifest_from_before_lists_held_their_time_counts_as_missing(): void
    {
        $list = ['viewPaths' => ['tickets' => '/x'], 'appVersion' => '3.13.2'];
        file_put_contents($this->manifestDirectory.'/viewPaths.php', '<?php return '.var_export($list, true).';');

        $this->assertNull($this->repository('3.13.2')->loadManifest('viewPaths'));
    }
}
