<?php

namespace Unit\app\Domain\Plugins\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Leantime\Domain\Plugins\Services\PluginArchive;
use Unit\TestCase;

/**
 * The marketplace archive must be verified before anything reaches the plugin directory: unsafe
 * entries are refused before extraction, the phar signature is checked in a staging directory,
 * and the installed version is only replaced once both pass. Phars are assembled byte-for-byte in
 * the phar file format (phar.readonly forbids building them with the Phar class in tests).
 */
final class PluginArchiveTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'plugin-archive-test-'.bin2hex(random_bytes(8));
        mkdir($this->workDir, 0700, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workDir);

        parent::tearDown();
    }

    /**
     * An OpenSSL-signed phar (Phar::OPENSSL, SHA-1 digest) and its public key, laid out as the
     * phar extension writes them: content, signature, signature length, flags, "GBMB".
     *
     * @return array{0: string, 1: string} [phar bytes, public key PEM]
     */
    private function opensslSignedPhar(string $content = "<?php __HALT_COMPILER(); ?>\nplugin-body"): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA1);
        $publicKey = openssl_pkey_get_details($key)['key'];

        $phar = $content.$signature.pack('V', strlen($signature)).pack('V', 0x0010).'GBMB';

        return [$phar, $publicKey];
    }

    /**
     * @param  array<string, string>  $entries  entry name => content
     */
    private function makeZip(array $entries): string
    {
        $zipPath = $this->workDir.DIRECTORY_SEPARATOR.'download-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $zipPath;
    }

    private function existingPluginDir(): string
    {
        $pluginDir = $this->workDir.DIRECTORY_SEPARATOR.'plugins'.DIRECTORY_SEPARATOR.'Notes';
        mkdir($pluginDir, 0700, true);
        file_put_contents($pluginDir.DIRECTORY_SEPARATOR.'Notes.phar', 'installed-version');

        return $pluginDir;
    }

    public function test_installs_a_correctly_signed_archive_replacing_the_old_version(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $zipPath = $this->makeZip(['Notes.phar' => $phar, 'Notes.phar.pubkey' => $publicKey]);
        $pluginDir = $this->existingPluginDir();

        (new PluginArchive)->install($zipPath, 'Notes', $pluginDir);

        $this->assertSame($phar, file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertSame($publicKey, file_get_contents($pluginDir.'/Notes.phar.pubkey'));
    }

    public function test_install_swaps_in_place_and_leaves_no_staging_directories(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $pluginDir = $this->existingPluginDir();
        file_put_contents($pluginDir.'/stale-file.php', 'from the old version');

        (new PluginArchive)->install($this->makeZip(['Notes.phar' => $phar, 'Notes.phar.pubkey' => $publicKey]), 'Notes', $pluginDir);

        $this->assertFileDoesNotExist($pluginDir.'/stale-file.php');
        $this->assertSame(['Notes'], array_values(array_diff(scandir(dirname($pluginDir)), ['.', '..'])));
    }

    public function test_a_copy_that_stops_halfway_leaves_nothing_behind(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $zip = $this->makeZip(['Notes.phar' => $phar, 'Notes.phar.pubkey' => $publicKey]);
        $pluginDir = $this->existingPluginDir();
        $kept = $this->workDir.'/kept/Notes';

        // A full disk: PHP's warning reaches Leantime as an exception, with part of the files written.
        // The log is on the same disk.
        Log::shouldReceive('error')->once()->andThrow(new \UnexpectedValueException('The log could not be written'));
        File::partialMock()->shouldReceive('copyDirectory')->andReturnUsing(function (string $from, string $to): bool {
            mkdir($to, 0700, true);
            file_put_contents($to.'/part', 'part');

            throw new \ErrorException('copy(): No space left on device');
        });

        try {
            (new PluginArchive)->install($zip, 'Notes', $pluginDir, $kept);
            $this->fail('The copy failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('was not created', $e->getMessage());
        }

        $this->assertSame(['Notes'], array_values(array_diff(scandir(dirname($pluginDir)), ['.', '..'])));
        $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertDirectoryDoesNotExist($kept);
    }

    /** An update keeps the version it replaced outside the plugin folder, and restore() brings it back. */
    public function test_update_keeps_the_previous_version_and_restore_brings_it_back(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $pluginDir = $this->existingPluginDir();
        $keptDir = $this->workDir.DIRECTORY_SEPARATOR.'previous'.DIRECTORY_SEPARATOR.'Notes';

        $archive = new PluginArchive;
        $archive->install($this->makeZip(['Notes.phar' => $phar, 'Notes.phar.pubkey' => $publicKey]), 'Notes', $pluginDir, $keptDir);

        $this->assertSame($phar, file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertSame('installed-version', file_get_contents($keptDir.'/Notes.phar'));
        // Nothing next to the plugin folder: the kept copy lives elsewhere.
        $this->assertSame(['Notes'], array_values(array_diff(scandir(dirname($pluginDir)), ['.', '..'])));

        $archive->restore($keptDir, $pluginDir);

        $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertDirectoryDoesNotExist($keptDir);
    }

    public function test_restore_without_a_kept_version_fails_and_changes_nothing(): void
    {
        $pluginDir = $this->existingPluginDir();

        try {
            (new PluginArchive)->restore($this->workDir.'/previous/Missing', $pluginDir);
            $this->fail('restore() should refuse a missing kept version');
        } catch (\RuntimeException) {
            $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
        }
    }

    public function test_installs_when_no_previous_version_exists(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $pluginDir = $this->workDir.'/plugins/Fresh';
        mkdir(dirname($pluginDir), 0700, true);

        (new PluginArchive)->install($this->makeZip(['Fresh.phar' => $phar, 'Fresh.phar.pubkey' => $publicKey]), 'Fresh', $pluginDir);

        $this->assertSame($phar, file_get_contents($pluginDir.'/Fresh.phar'));
    }

    public function test_refuses_a_tampered_phar_and_keeps_the_installed_version(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $tampered = 'X'.substr($phar, 1);
        $zipPath = $this->makeZip(['Notes.phar' => $tampered, 'Notes.phar.pubkey' => $publicKey]);
        $pluginDir = $this->existingPluginDir();

        try {
            (new PluginArchive)->install($zipPath, 'Notes', $pluginDir);
            $this->fail('A phar whose signature does not match must be refused');
        } catch (\RuntimeException) {
        }

        $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
    }

    public function test_refuses_an_archive_with_a_traversal_entry_before_extracting(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        // Extraction happens in a staging directory directly under sys_get_temp_dir(), so one `../`
        // hop would land exactly here.
        $escapedName = 'escaped-'.bin2hex(random_bytes(8)).'.php';
        $escapeTarget = sys_get_temp_dir().DIRECTORY_SEPARATOR.$escapedName;
        $zipPath = $this->makeZip([
            'Notes.phar' => $phar,
            'Notes.phar.pubkey' => $publicKey,
            '../'.$escapedName => '<?php echo 1;',
        ]);
        $pluginDir = $this->existingPluginDir();

        try {
            (new PluginArchive)->install($zipPath, 'Notes', $pluginDir);
            $this->fail('A path-traversal entry must be refused');
        } catch (\RuntimeException) {
        }

        $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertFileDoesNotExist($escapeTarget);
    }

    public function test_refuses_unsigned_files_beside_the_signed_phar(): void
    {
        [$phar, $publicKey] = $this->opensslSignedPhar();
        $zipPath = $this->makeZip([
            'Notes.phar' => $phar,
            'Notes.phar.pubkey' => $publicKey,
            'composer.json' => '{"name":"notes"}',
            'register.php' => '<?php',
        ]);
        $pluginDir = $this->existingPluginDir();

        try {
            (new PluginArchive)->install($zipPath, 'Notes', $pluginDir);
            $this->fail('Files not covered by the phar signature must be refused');
        } catch (\RuntimeException) {
        }

        $this->assertSame('installed-version', file_get_contents($pluginDir.'/Notes.phar'));
        $this->assertFileDoesNotExist($pluginDir.'/register.php');
    }

    public function test_refuses_an_archive_without_the_expected_phar(): void
    {
        $zipPath = $this->makeZip(['Other.phar' => 'x', 'index.php' => '<?php']);
        $pluginDir = $this->existingPluginDir();

        $this->expectException(\RuntimeException::class);

        (new PluginArchive)->install($zipPath, 'Notes', $pluginDir);
    }

    public function test_refuses_an_openssl_signed_phar_without_its_public_key(): void
    {
        [$phar] = $this->opensslSignedPhar();
        $pharPath = $this->workDir.'/Lonely.phar';
        file_put_contents($pharPath, $phar);

        $this->assertFalse(PluginArchive::hasValidPharSignature($pharPath));
    }

    public function test_verifies_hash_signed_phars(): void
    {
        $content = "<?php __HALT_COMPILER(); ?>\nbody";
        $pharPath = $this->workDir.'/Hashed.phar';

        file_put_contents($pharPath, $content.hash('sha256', $content, true).pack('V', 0x0003).'GBMB');
        $this->assertTrue(PluginArchive::hasValidPharSignature($pharPath));

        file_put_contents($pharPath, $content.'tampered'.hash('sha256', $content, true).pack('V', 0x0003).'GBMB');
        $this->assertFalse(PluginArchive::hasValidPharSignature($pharPath));

        file_put_contents($pharPath, 'not a phar at all');
        $this->assertFalse(PluginArchive::hasValidPharSignature($pharPath));
    }

    public function test_entry_name_rules(): void
    {
        $this->assertTrue(PluginArchive::isSafeEntryName('Notes.phar'));
        $this->assertTrue(PluginArchive::isSafeEntryName('sub/dir/file.php'));

        $this->assertFalse(PluginArchive::isSafeEntryName('../x.php'));
        $this->assertFalse(PluginArchive::isSafeEntryName('a/../../x.php'));
        $this->assertFalse(PluginArchive::isSafeEntryName('/etc/passwd'));
        $this->assertFalse(PluginArchive::isSafeEntryName('C:/x.php'));
        $this->assertFalse(PluginArchive::isSafeEntryName('a\\..\\x.php'));
        $this->assertFalse(PluginArchive::isSafeEntryName("a\0.php"));
        $this->assertFalse(PluginArchive::isSafeEntryName(''));
    }
}
