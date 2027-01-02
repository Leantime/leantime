<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Support;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Support\FullExportFile;
use Unit\TestCase;

/**
 * Reading a full export: a right one is read completely, and everything else is refused with a reason.
 */
final class FullExportFileTest extends TestCase
{
    private const ABOUT = ['format' => 'leantime-export', 'formatVersion' => 1, 'leantimeVersion' => '3.20.0', 'databaseVersion' => '3.5.44', 'source' => 'https://old.example.test', 'created' => '2027-01-04T09:00:00Z'];

    private const DATA = [
        'clients' => [],
        'todos' => [['id' => 1, 'title' => "Two\nlines, \"quotes\" }], ✓"], ['id' => 2, 'title' => 'Second']],
        'files' => [['id' => 1, 'file' => 'files/abc.txt'], ['id' => 2, 'file' => 'files/abc.txt'], ['id' => 3, 'file' => null]],
        'settings' => [['key' => 'companysettings.sitename', 'value' => 'Pantry'], ['key' => 'companysettings.language', 'value' => 'en-US']],
    ];

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'lt-full-import');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        parent::tearDown();
    }

    public function test_a_right_file_is_read_completely(): void
    {
        $file = $this->file($this->exportJson());

        $this->assertSame([
            'leantimeVersion' => '3.20.0', 'source' => 'https://old.example.test', 'created' => '2027-01-04T09:00:00Z',
            'counts' => ['clients' => 0, 'todos' => 2, 'files' => 3, 'settings' => 2], 'uploads' => 1, 'notIncluded' => ['always' => ['Passwords']],
        ], $file->check());

        $rows = [];
        foreach ($file->rows() as $section => $row) {
            $rows[$section][] = $row;
        }
        $this->assertSame(array_filter(self::DATA), $rows);
    }

    public function test_a_file_without_any_data_is_read(): void
    {
        $this->assertSame(['clients' => 0], $this->file($this->exportJson(data: ['clients' => []]), [])->check()['counts']);
    }

    public function test_a_long_text_is_read_as_one_row(): void
    {
        $text = str_repeat('Some text ✓ ', 50000);
        $file = $this->file($this->exportJson(data: ['todos' => [['id' => 1, 'title' => $text], ['id' => 2, 'title' => 'Next']]]), []);

        $this->assertSame(['todos' => 2], $file->check()['counts']);
        $this->assertSame([$text, 'Next'], array_column(iterator_to_array($file->rows(), false), 'title'));
    }

    public function test_a_file_from_an_older_leantime_is_read(): void
    {
        $this->assertSame(1, $this->file($this->exportJson(['databaseVersion' => '3.5.9']))->check()['uploads']);
    }

    /**
     * @dataProvider changes
     *
     * @param  \Closure(string): string  $change  What happened to leantime.json.
     */
    public function test_a_changed_file_is_refused(\Closure $change, string $why = 'damaged'): void
    {
        $json = $this->exportJson();
        $changed = $change($json);
        $this->assertNotSame($json, $changed);

        $this->assertRefused($why, fn (): array => $this->file($changed)->check());
    }

    /** @return array<string, array{0: \Closure(string): string, 1?: string}> */
    public static function changes(): array
    {
        $replace = fn (string $from, string $to): \Closure => fn (string $json): string => str_replace($from, $to, $json);

        return [
            'cut off' => [fn (string $json): string => substr($json, 0, -40)],
            'cut off after a row' => [fn (string $json): string => substr($json, 0, (int) strpos($json, '{"id":2'))],
            'a row is gone' => [$replace('{"id":2,"title":"Second"}', '')],
            'fewer rows than counted' => [$replace('"todos":2', '"todos":3')],
            'a count that is no number' => [$replace('"todos":2', '"todos":true')],
            'an empty section without a count' => [$replace('"clients":0', '"clients":null')],
            'a count for a section that is not there' => [$replace('"clients":0', '"clients":0,"ideas":0')],
            'a section that is not counted' => [$replace('"clients":0,', '')],
            'counts at the start too' => [$replace('"formatVersion"', '"counts":{"todos":2},"formatVersion"')],
            'a comma missing after the start' => [$replace("Z\",\n", "Z\"\n"), 'not_an_export'],
            'more data at the start' => [$replace('"formatVersion"', '"data":{"todos":[]},"formatVersion"')],
            'more data at the end' => [$replace('"notIncluded"', '"data":null,"notIncluded"')],
            'a start that is closed' => [$replace("Z\",\n", "Z\"}\n")],
            'a comma too many after the start' => [$replace("Z\",\n", "Z\",,\n"), 'not_an_export'],
            'a comma too many after a row' => [$replace("},\n{\"id\":2,\"title\"", "},,\n{\"id\":2,\"title\"")],
            'a comma missing between sections' => [$replace("],\n\"files\"", "]\n\"files\"")],
            'an id twice' => [$replace('{"id":2,"title"', '{"id":1,"title"')],
            'no id' => [$replace('{"id":2,"title"', '{"title"')],
            'an id that is no number' => [$replace('{"id":2,"title"', '{"id":"2 or 1","title"')],
            'a setting twice' => [$replace('companysettings.language', 'companysettings.sitename')],
            'a section twice' => [$replace('"clients":[', '"todos":[')],
            'a broken row' => [$replace('"Second"', '"Second')],
            'a row that is no object' => [$replace('{"id":2,"title":"Second"}', '[{"id":2}]')],
            'a file that is not there' => [$replace('"id":1,"file":"files/abc.txt"', '"id":1,"file":"files/other.txt"')],
            'a path outside the ZIP' => [$replace('"id":1,"file":"files/abc.txt"', '"id":1,"file":"../config/.env"')],
            'no file uses the upload' => [$replace('"files/abc.txt"', 'null')],
            'something after the end' => [fn (string $json): string => $json."\n{}"],
            'laid out differently' => [fn (string $json): string => (string) json_encode(json_decode($json))],
            'another JSON file' => [fn (): string => '[{"name":"A board"}]', 'not_an_export'],
            'another format' => [$replace('leantime-export', 'other-export'), 'not_an_export'],
            'a newer format' => [$replace('"formatVersion":1', '"formatVersion":2'), 'newer'],
            'a newer database' => [$replace('3.5.44', '3.5.100'), 'newer'],
            'no real version' => [$replace('3.5.44', 'latest')],
        ];
    }

    /** @dataProvider names */
    public function test_a_zip_with_anything_else_in_it_is_refused(string $name): void
    {
        $this->assertRefused('damaged', fn (): array => $this->file($this->exportJson(), ['files/abc.txt' => 'abc', $name => 'x'])->check());
    }

    /** @return array<string, array{string}> */
    public static function names(): array
    {
        return array_map(fn (string $name): array => [$name], [
            'up' => 'files/../../config/.env', 'absolute' => '/etc/passwd', 'backslash' => 'files/..\\x.txt', 'folder' => 'files/deep/x.txt',
            'hidden' => 'files/.htaccess', 'beside' => 'index.php', 'unused' => 'files/unused.txt', 'line break' => "files/x\n",
        ]);
    }

    public function test_something_that_is_no_export_is_refused(): void
    {
        foreach (['', 'just text', "PK\x03\x04 broken"] as $content) {
            file_put_contents($this->path, $content);
            $this->assertRefused('not_an_export', fn (): FullExportFile => new FullExportFile($this->path, '3.5.44'));
        }
        $this->assertRefused('not_an_export', fn (): FullExportFile => $this->file(null));
        $this->assertRefused('not_an_export', fn (): FullExportFile => new FullExportFile($this->path.'-missing', '3.5.44'));
    }

    public function test_bytes_changed_inside_the_zip_are_noticed(): void
    {
        $this->file($this->exportJson(), store: true);
        $zip = (string) file_get_contents($this->path);
        file_put_contents($this->path, str_replace('Second', 'SECOND', $zip));

        $this->assertRefused('damaged', fn (): array => (new FullExportFile($this->path, '3.5.44'))->check());
    }

    public function test_a_small_zip_that_unpacks_to_something_huge_is_refused(): void
    {
        $this->assertRefused('damaged', fn (): array => $this->file($this->exportJson(), ['files/abc.txt' => str_repeat("\0", 70 * 1024 * 1024)])->check());
    }

    public function test_a_zip_that_lies_about_its_packed_size_is_refused(): void
    {
        $this->file($this->exportJson(), ['files/abc.txt' => str_repeat("\0", 70 * 1024 * 1024)]);
        $zip = (string) file_get_contents($this->path);
        // The list at the end of the ZIP says for every entry how large it is when packed, at byte 20.
        $entry = strrpos($zip, "PK\x01\x02");
        $this->assertNotFalse($entry);
        file_put_contents($this->path, substr_replace($zip, pack('V', 60 * 1024 * 1024), $entry + 20, 4));

        $this->assertRefused('damaged', fn () => (new FullExportFile($this->path, '3.5.44'))->check());
    }

    /**
     * leantime.json the way the export writes it.
     *
     * @param  array<string, mixed>  $about
     * @param  array<string, array<int, array<string, mixed>>>  $data
     */
    private function exportJson(array $about = [], array $data = self::DATA): string
    {
        $encode = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sections = [];
        foreach ($data as $name => $rows) {
            $sections[] = "\n\"".$name.'":['.($rows === [] ? '' : "\n".implode(",\n", array_map($encode, $rows))).']';
        }

        return substr($encode($about + self::ABOUT), 0, -1).",\n\"data\":{".implode(',', $sections)."\n},\n"
            .substr($encode(['counts' => array_map(count(...), $data), 'notIncluded' => ['always' => ['Passwords']]]), 1);
    }

    /** @param  array<string, string>  $files */
    private function file(?string $json, array $files = ['files/abc.txt' => 'abc'], bool $store = false): FullExportFile
    {
        $zip = new \ZipArchive;
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (($json === null ? [] : ['leantime.json' => $json]) + $files as $name => $content) {
            $zip->addFromString($name, $content);
            if ($store) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
        }
        $zip->close();

        return new FullExportFile($this->path, '3.5.44');
    }

    private function assertRefused(string $why, \Closure $read): void
    {
        try {
            $read();
        } catch (ValidationException $e) {
            $this->assertSame(['file' => ['notification.full_import_'.$why]], $e->getErrorData());

            return;
        }
        $this->fail('The file was accepted.');
    }
}
