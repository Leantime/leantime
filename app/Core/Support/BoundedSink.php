<?php

namespace Leantime\Core\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A download target (Guzzle `sink`) that holds at most $limit bytes. Past the limit it reports a
 * short write, which makes cURL abort the transfer right away (error 23), so an oversized download
 * stops instead of being fetched in full. Throwing from a cURL callback doesn't stop a transfer;
 * a short write does.
 *
 * Use reset() from Guzzle's `on_headers` option when a request may be redirected: each response
 * then starts empty, so a redirect's body never ends up in the file.
 */
final class BoundedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private int $written = 0;

    private bool $exceeded = false;

    private StreamInterface $stream;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    public function write($string): int
    {
        $length = strlen($string);

        if ($this->written + $length > $this->limit) {
            $this->exceeded = true;

            return 0;
        }

        $this->written += $length;

        return $this->stream->write($string);
    }

    /** Whether more than the limit was offered: the download was cut off. */
    public function exceeded(): bool
    {
        return $this->exceeded;
    }

    /** Empties the sink for the next response (a redirect's target). */
    public function reset(): void
    {
        $this->stream->rewind();
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
        $this->written = 0;
    }

    /** Everything written so far. */
    public function contents(): string
    {
        $this->stream->rewind();

        return $this->stream->getContents();
    }
}
