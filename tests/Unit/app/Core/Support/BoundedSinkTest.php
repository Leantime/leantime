<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Support\BoundedSink;
use Unit\TestCase;

/**
 * A download is cut off as soon as it passes the limit: past it the sink reports a short write,
 * which makes cURL abort the transfer (throwing from a cURL callback doesn't).
 */
final class BoundedSinkTest extends TestCase
{
    public function test_a_write_past_the_limit_is_refused_with_a_short_write(): void
    {
        $sink = new BoundedSink(10);

        $this->assertSame(6, $sink->write('123456'));
        $this->assertSame(0, $sink->write('78901'));
        $this->assertTrue($sink->exceeded());
        $this->assertSame('123456', $sink->contents());
    }

    public function test_reset_starts_the_next_response_empty(): void
    {
        $sink = new BoundedSink(10);
        $sink->write('redirect!');
        $sink->reset();
        $sink->write('file');

        $this->assertSame('file', $sink->contents());
        $this->assertFalse($sink->exceeded());
    }
}
