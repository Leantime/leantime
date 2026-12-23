<?php

namespace Leantime\Domain\Notifications\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Leantime\Domain\Setting\Services\Setting;

/**
 * The Leantime news feed in the header.
 *
 * One stored copy of the feed serves everyone on the installation. It is refreshed at most every
 * few hours, after a response was sent, so showing the unread dot never waits for leantime.io.
 * What a person has seen stays their own setting.
 *
 * @api
 */
class News
{
    private const FEED_URL = 'https://leantime.io/category/leantime-updates/feature-updates/feed/';

    private const FEED_CACHE_KEY = 'notifications.news.feed';

    private const FAILED_CACHE_KEY = 'notifications.news.failed';

    /** The stored feed is refreshed when it is older than this. */
    private const REFRESH_AFTER_SECONDS = 6 * 3600;

    /** A stored feed that could not be refreshed is still shown for this long. */
    private const KEEP_SECONDS = 7 * 86400;

    /** After a failed download, leantime.io is not asked again for this long. */
    private const RETRY_AFTER_SECONDS = 15 * 60;

    /** Longer than a download can take (see download()). */
    private const LOCK_SECONDS = 10;

    private readonly Setting $settingService;

    /**
     * __construct - get database connection
     *
     *
     * @api
     */
    public function __construct(
        Setting $settingService
    ) {
        $this->settingService = $settingService;
    }

    /**
     * The feed for the news panel. Remembers the newest item as seen by this person.
     *
     * @param  int  $userId  The person who opened the panel.
     * @return false|\SimpleXMLElement The feed, or false when news is off or leantime.io can't be reached.
     */
    public function getLatest(int $userId): false|\SimpleXMLElement
    {
        if (! env('LEAN_NEWS_ENABLED', true)) {
            return false;
        }

        try {
            $rss = $this->getFeed();
        } catch (\Exception $e) {
            return false;
        }

        $this->settingService->saveSetting('usersettings.'.$userId.'.lastNewsGuid', $this->latestGuid($rss));

        return $rss;
    }

    /**
     * Whether the newest item is one this person has not seen yet.
     *
     * Runs on every page, so it only looks at the stored feed. Without one the answer is false, and
     * the feed is downloaded after the response for the next page.
     *
     * @param  int  $userId  The signed-in person.
     */
    public function hasNews(int $userId): bool
    {
        if (! env('LEAN_NEWS_ENABLED', true)) {
            return false;
        }

        $stored = $this->storedFeed();
        $this->refreshAfterResponseIfDue($stored);

        if ($stored === null) {
            return false;
        }

        return $this->settingService->getSetting('usersettings.'.$userId.'.lastNewsGuid') !== $stored['guid'];
    }

    /**
     * The news feed: the stored copy, or a download when there is none yet.
     *
     * @return \SimpleXMLElement The parsed feed
     *
     * @throws \Exception When there is no stored copy and leantime.io can't be reached
     *
     * @api
     */
    public function getFeed()
    {
        $stored = $this->storedFeed();

        if ($stored === null) {
            // The first download may be running for another request: wait for it instead of repeating it.
            $this->refresh(waitSeconds: self::LOCK_SECONDS);
            $stored = $this->storedFeed();
        } else {
            $this->refreshAfterResponseIfDue($stored);
        }

        if ($stored === null) {
            throw new \Exception('The news feed is not available');
        }

        return $this->parse($stored['xml']);
    }

    /**
     * @return array{xml: string, guid: string, fetchedAt: int}|null
     */
    private function storedFeed(): ?array
    {
        $stored = Cache::store('installation')->get(self::FEED_CACHE_KEY);

        return is_array($stored) && isset($stored['xml'], $stored['guid'], $stored['fetchedAt']) ? $stored : null;
    }

    /**
     * @param  array{xml: string, guid: string, fetchedAt: int}|null  $stored
     */
    private function isDue(?array $stored): bool
    {
        if (Cache::store('installation')->has(self::FAILED_CACHE_KEY)) {
            return false;
        }

        return $stored === null || $stored['fetchedAt'] <= now()->getTimestamp() - self::REFRESH_AFTER_SECONDS;
    }

    /**
     * @param  array{xml: string, guid: string, fetchedAt: int}|null  $stored
     */
    private function refreshAfterResponseIfDue(?array $stored): void
    {
        if ($this->isDue($stored)) {
            app()->terminating(fn () => $this->refresh());
        }
    }

    /**
     * Downloads and stores the feed if that is due. One request at a time does this.
     *
     * A failed download leaves the stored copy alone and is remembered, so an installation without
     * internet access asks (and logs) four times an hour at most, not on every page.
     *
     * @param  int  $waitSeconds  How long to wait for a download another request has started.
     */
    private function refresh(int $waitSeconds = 0): void
    {
        $cache = Cache::store('installation');
        $lock = $cache->lock('notifications.news.refresh', self::LOCK_SECONDS);

        try {
            if ($waitSeconds > 0) {
                $lock->block($waitSeconds);
            } elseif (! $lock->get()) {
                return;
            }
        } catch (LockTimeoutException) {
            return;
        }

        try {
            if (! $this->isDue($this->storedFeed())) {
                return;
            }

            $xml = $this->download();
            $cache->put(self::FEED_CACHE_KEY, [
                'xml' => $xml,
                'guid' => $this->latestGuid($this->parse($xml)),
                'fetchedAt' => now()->getTimestamp(),
            ], self::KEEP_SECONDS);
        } catch (\Throwable $e) {
            $cache->put(self::FAILED_CACHE_KEY, true, self::RETRY_AFTER_SECONDS);
            Log::warning('Could not connect to news server.');
            Log::warning($e);
        } finally {
            $lock->release();
        }
    }

    private function download(): string
    {
        return Http::accept('application/xml')
            // Fail fast when the server (or CI runner) has no egress. (#3372/#3373)
            ->connectTimeout(2)
            ->timeout(5)
            ->get(self::FEED_URL)
            ->throw()
            ->body();
    }

    private function parse(string $xml): \SimpleXMLElement
    {
        if (! function_exists('simplexml_load_string')) {
            throw new \Exception('Simple XML extension is not installed');
        }

        $feed = simplexml_load_string($xml);

        if (! $feed instanceof \SimpleXMLElement || ! isset($feed->channel->item[0])) {
            throw new \Exception('The news feed has no items');
        }

        return $feed;
    }

    private function latestGuid(\SimpleXMLElement $feed): string
    {
        return (string) $feed->channel->item[0]->guid;
    }
}
