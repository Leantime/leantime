<?php

namespace Unit\app\Domain\Connector\Repositories;

use Leantime\Domain\Connector\Repositories\ImportedItems;
use Unit\TestCase;

/**
 * Where imported items came from: the indexed "{source}:{key}" and meta that fits its column.
 */
final class ImportedItemsTest extends TestCase
{
    public function test_the_key_fits_the_indexed_column(): void
    {
        $this->assertSame('jira:WEB-1', ImportedItems::sourceType('jira', 'WEB-1'));

        $long = ImportedItems::sourceType('jira', str_repeat('A', 80));
        $this->assertLessThanOrEqual(45, strlen($long));
        $this->assertStringStartsWith('jira:#', $long);
        $this->assertNotSame($long, ImportedItems::sourceType('jira', str_repeat('B', 80)));

        // A long source name: still within the column, still distinct, and every key of the
        // source starts with the same prefix, so remember() and all() find them all.
        $source = str_repeat('s', 60);
        foreach (['WEB-1', 'WEB-2', str_repeat('K', 80)] as $key) {
            $type = ImportedItems::sourceType($source, $key);
            $this->assertLessThanOrEqual(45, strlen($type));
            $this->assertStringStartsWith(ImportedItems::sourcePrefix($source), $type);
        }
        $this->assertNotSame(ImportedItems::sourceType($source, 'WEB-1'), ImportedItems::sourceType($source, 'WEB-2'));
        $this->assertNotSame(ImportedItems::sourcePrefix($source), ImportedItems::sourcePrefix(str_repeat('t', 60)));
    }

    public function test_meta_fits_its_column_and_always_keeps_the_key(): void
    {
        $values = [];
        for ($i = 1; $i <= 200; $i++) {
            $values['Comment ('.$i.')'] = str_repeat('x', 2000);
        }

        $meta = ImportedItems::meta('WEB-1', '10001', $values);
        $decoded = json_decode($meta, true);

        $this->assertLessThanOrEqual(60000, strlen($meta));
        $this->assertSame(['WEB-1', '10001', true], [$decoded['key'], $decoded['ref'], $decoded['cut']]);
        $this->assertSame(1000, mb_strlen($decoded['values']['Comment (1)']), 'a long value is shortened');
        $this->assertArrayNotHasKey('Comment (200)', $decoded['values'], 'the last values are left out');

        $small = json_decode(ImportedItems::meta('WEB-2', null, ['Team' => 'Platform']), true);
        $this->assertSame(['Team' => 'Platform'], $small['values']);
        $this->assertArrayNotHasKey('cut', $small);
    }
}
