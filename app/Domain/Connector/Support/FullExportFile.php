<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Support;

use Leantime\Core\Exceptions\ValidationException;

/**
 * Reads the ZIP of a full export: leantime.json and the uploaded files.
 *
 * Nothing is unpacked and nothing is saved. leantime.json has one row on every line and is read line by
 * line, so a large workspace doesn't have to fit into memory. Call check() before using anything in it.
 */
final class FullExportFile
{
    /** The newest file format this version can read. */
    public const FORMAT_VERSION = 1;

    /** The longest line, in bytes. One row is one line. */
    private const MAX_LINE = 64 * 1024 * 1024;

    /** How much is read at once, in bytes. */
    private const PART = 64 * 1024;

    /** A ZIP that unpacks to more than this many times its size, and to more than MAX_LINE, is refused. */
    private const MAX_RATIO = 200;

    private readonly \ZipArchive $zip;

    private int $size = 0;

    /** @var array<string, mixed> What stands before and after the data. */
    private array $about = [];

    /** @var array<string, int> How many rows were read, by section. */
    private array $counts = [];

    /**
     * @param  string  $path  Where the ZIP is on this server.
     * @param  string  $databaseVersion  The database version of this Leantime.
     *
     * @throws ValidationException When it isn't a ZIP with a leantime.json.
     */
    public function __construct(private readonly string $path, private readonly string $databaseVersion)
    {
        $this->zip = new \ZipArchive;
        // An empty file is a deprecated ZIP for PHP.
        if (! is_file($path) || filesize($path) === 0 || $this->zip->open($path, \ZipArchive::RDONLY) !== true || $this->zip->locateName('leantime.json') === false) {
            throw self::refuse('not_an_export');
        }
    }

    /**
     * Reads the whole file once and refuses it when anything is wrong with it.
     *
     * @param  (callable(string, array<string, mixed>): void)|null  $each  Gets the section and the content of every row, before the end of the file is checked.
     * @return array{leantimeVersion: string, source: string, created: string, counts: array<string, int>, uploads: int, notIncluded: array<string, mixed>}
     *
     * @throws ValidationException When it isn't an export, is damaged or changed, or comes from a newer Leantime.
     */
    public function check(?callable $each = null): array
    {
        $uploads = $this->uploads();
        $ids = [];
        $used = [];

        foreach ($this->rows() as $section => $row) {
            // Settings have a name instead of an id.
            $id = $row[$section === 'settings' ? 'key' : 'id'] ?? null;
            $right = $section === 'settings' ? is_string($id) && $id !== '' : is_int($id) && $id > 0;
            if (! $right || isset($ids[$section][$id])) {
                throw self::refuse('damaged');
            }
            $ids[$section][$id] = true;
            if ($each !== null) {
                $each($section, $row);
            }

            if ($section === 'files' && ($row['file'] ?? null) !== null) {
                if (! is_string($row['file']) || ! isset($uploads[$row['file']])) {
                    throw self::refuse('damaged');
                }
                $used[$row['file']] = true;
            }
        }

        // Every section with the number of rows that were really there; "2" or true is not a count.
        self::expect(($this->about['counts'] ?? null) === $this->counts && count($used) === count($uploads));

        return [
            'leantimeVersion' => self::text($this->about['leantimeVersion'] ?? ''),
            'source' => self::text($this->about['source'] ?? ''),
            'created' => self::text($this->about['created'] ?? ''),
            'counts' => $this->counts,
            'uploads' => count($uploads),
            'notIncluded' => is_array($this->about['notIncluded'] ?? null) ? $this->about['notIncluded'] : [],
        ];
    }

    /**
     * All rows in the order of the file, each with the name of its section as the key.
     *
     * @return \Generator<string, array<string, mixed>>
     *
     * @throws ValidationException When the file is damaged, changed or from a newer Leantime.
     */
    public function rows(): \Generator
    {
        $lines = $this->lines();
        $header = self::next($lines);
        $this->about = self::decode((string) preg_replace('/,$/D', '}', $header), 'not_an_export');
        $this->refuseOtherFormats();
        self::expect(str_ends_with($header, ',') && self::next($lines) === '"data":{');

        $this->counts = [];
        $line = self::next($lines);
        while ($line !== '},') {
            self::expect(preg_match('/^"(\w+)":\[(\],?)?$/', $line, $start) === 1 && ! isset($this->counts[$start[1]]));
            $section = $start[1];
            $this->counts[$section] = 0;
            $end = $start[2] ?? '';

            while ($end === '') {
                // A row ends with "}," and the last one of a section with "}]" or "}],".
                self::expect(preg_match('/\}(,|\],?)$/D', $line = self::next($lines), $match) === 1);
                $end = $match[1] === ',' ? '' : $match[1];

                $this->counts[$section]++;

                yield $section => self::decode(substr($line, 0, -strlen($match[1])));
            }

            $line = self::next($lines);
            self::expect(($end === ']') === ($line === '},'));
        }

        $footer = self::decode('{'.self::next($lines));
        self::expect(! $lines->valid() && array_intersect_key($this->about, $footer) === []);
        $this->about += $footer;
        // The rows are the only data: a second one here would be ignored without a word.
        self::expect(! array_key_exists('data', $this->about));
    }

    /** How many bytes everything in the ZIP has without compression. */
    public function unpackedSize(): int
    {
        $this->uploads();

        return $this->size;
    }

    /**
     * Unpacks the uploaded files one after the other, and checks that each is complete.
     *
     * @param  callable(string, resource): void  $store  Gets the stored name of a file and its content. Both are gone afterwards.
     *
     * @throws ValidationException When a file is damaged.
     */
    public function eachUpload(callable $store): void
    {
        foreach (array_keys($this->uploads()) as $name) {
            $entry = $this->zip->statName($name) ?: throw self::refuse('damaged');
            $packed = $this->zip->getStream($name) ?: throw self::refuse('damaged');
            $file = tmpfile() ?: throw new \RuntimeException('Could not create a temporary file for the import.');

            try {
                // One byte more than it says: a file that goes on after that is as wrong as a short one.
                // PHP warns about a damaged one, which would become an error page instead of our message.
                $size = @stream_copy_to_stream($packed, $file, $entry['size'] + 1);
                self::expect($size === $entry['size'] && hash_file('crc32b', stream_get_meta_data($file)['uri']) === sprintf('%08x', $entry['crc']));
                rewind($file);
                $store(substr($name, strlen('files/')), $file);
            } finally {
                fclose($packed);
                // S3 closes what it has sent.
                if (is_resource($file)) {
                    fclose($file);
                }
            }
        }
    }

    /**
     * The names of the uploaded files in the ZIP. Every file in it has to be one of them or leantime.json.
     *
     * @return array<string, true>
     */
    private function uploads(): array
    {
        $names = [];
        $this->size = 0;
        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $entry = $this->zip->statIndex($index, \ZipArchive::FL_UNCHANGED) ?: throw self::refuse('damaged');
            $this->size += $entry['size'];

            $known = $entry['name'] === 'leantime.json' || preg_match('#^files/(?!\.)[^/\\\\\x00-\x1f]+$#D', $entry['name']) === 1;
            self::expect($known && $entry['encryption_method'] === \ZipArchive::EM_NONE && ! isset($names[$entry['name']]));
            $names[$entry['name']] = true;
        }
        // The size of the ZIP itself: what it says about its entries can be wrong, and they can share their content.
        self::expect($this->size <= max(self::MAX_LINE, filesize($this->path) * self::MAX_RATIO));

        unset($names['leantime.json']);

        return $names;
    }

    /**
     * The lines of leantime.json. After the last one, its length and checksum have to be right.
     *
     * @return \Generator<int, string>
     */
    private function lines(): \Generator
    {
        $entry = $this->zip->statName('leantime.json');
        $stream = $this->zip->getStream('leantime.json');
        if ($entry === false || ! is_resource($stream)) {
            throw self::refuse('damaged');
        }

        // No try/finally to close the stream: PHP can corrupt its memory when an exception ends a generator
        // that waits inside one. The stream closes by itself.
        $checksum = hash_init('crc32b');
        $size = 0;
        // A damaged ZIP makes fgets() warn and stop; the checks below see it.
        $line = '';
        while (($part = @fgets($stream, self::PART)) !== false) {
            hash_update($checksum, $part);
            $size += strlen($part);
            $line .= $part;
            self::expect($size <= $entry['size'] && strlen($line) <= self::MAX_LINE);
            if ($size < $entry['size'] && ! str_ends_with($part, "\n")) {
                continue;
            }

            // The last line is only used once the whole file is known to be right.
            if ($size === $entry['size']) {
                self::expect(hash_final($checksum) === sprintf('%08x', $entry['crc'] & 0xFFFFFFFF));
                yield rtrim($line, "\n");

                return;
            }
            yield rtrim($line, "\n");
            $line = '';
        }

        throw self::refuse('damaged');
    }

    /** Refuses a file that isn't an export, or that a newer Leantime wrote. */
    private function refuseOtherFormats(): void
    {
        if (($this->about['format'] ?? null) !== 'leantime-export') {
            throw self::refuse('not_an_export');
        }

        $format = $this->about['formatVersion'] ?? null;
        $database = $this->about['databaseVersion'] ?? null;
        self::expect(is_int($format) && $format > 0 && is_string($database) && preg_match('/^\d+(\.\d+)*$/D', $database) === 1);

        if ($format > self::FORMAT_VERSION || version_compare($database, $this->databaseVersion, '>')) {
            throw self::refuse('newer');
        }
    }

    /** @param  \Generator<int, string>  $lines */
    private static function next(\Generator $lines): string
    {
        self::expect($lines->valid());
        $line = $lines->current();
        $lines->next();

        return $line;
    }

    /** @return array<string, mixed> */
    private static function decode(string $json, string $otherwise = 'damaged'): array
    {
        $value = json_decode($json, true, 64);

        return is_array($value) && ! array_is_list($value) ? $value : throw self::refuse($otherwise);
    }

    /** A short text from the file to show to people. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, 255) : '';
    }

    private static function expect(bool $right): void
    {
        if (! $right) {
            throw self::refuse('damaged');
        }
    }

    private static function refuse(string $why): ValidationException
    {
        return new ValidationException(['file' => ['notification.full_import_'.$why]]);
    }
}
