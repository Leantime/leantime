<?php

namespace Unit\app\Domain\Notifications\Services;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Leantime\Domain\Notifications\Services\News;
use Leantime\Domain\Setting\Services\Setting;
use Unit\TestCase;

/**
 * The news feed is one stored copy for the whole installation; what somebody has seen is theirs.
 */
final class NewsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, string> */
    private array $settings = [];

    /** @var list<string|int> What leantime.io answers next: a guid, or an HTTP error status. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $store = new Repository(new ArrayStore);
        Cache::shouldReceive('store')->with('installation')->andReturn($store);

        Http::fake(function () {
            $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? 500);

            return is_int($answer) ? Http::response('', $answer) : Http::response($this->feed($answer));
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        unset($_ENV['LEAN_NEWS_ENABLED'], $_SERVER['LEAN_NEWS_ENABLED']);

        parent::tearDown();
    }

    public function test_the_unread_dot_never_downloads_while_the_page_waits(): void
    {
        $this->answers = ['post-1'];

        $this->assertFalse($this->news()->hasNews(1), 'nothing stored yet, so no dot');
        Http::assertNothingSent();

        $this->finishRequest();
        Http::assertSentCount(1);

        $this->assertTrue($this->news()->hasNews(1), 'the next page shows it');
    }

    public function test_one_download_serves_every_page_and_person_for_hours(): void
    {
        $this->answers = ['post-1'];
        $this->loadPage(1);

        foreach ([1, 2, 3] as $userId) {
            $this->loadPage($userId);
            $this->news()->getLatest($userId);
            $this->finishRequest();
        }

        Http::assertSentCount(1);
    }

    public function test_an_old_copy_is_shown_while_a_new_one_is_fetched_after_the_response(): void
    {
        $this->answers = ['post-1', 'post-2'];
        $this->loadPage(1);
        $this->news()->getLatest(1);

        $this->travelTo(now()->addHours(7));
        $this->assertFalse($this->news()->hasNews(1), 'still the copy this person has seen');
        Http::assertSentCount(1);

        $this->finishRequest();
        Http::assertSentCount(2);
        $this->assertTrue($this->news()->hasNews(1), 'post-2 is new');
    }

    public function test_opening_the_news_clears_the_dot_for_that_person_only(): void
    {
        $this->answers = ['post-1'];
        $this->loadPage(1);

        $feed = $this->news()->getLatest(1);

        $this->assertSame('post-1', (string) $feed->channel->item[0]->guid);
        $this->assertFalse($this->news()->hasNews(1));
        $this->assertTrue($this->news()->hasNews(2));
    }

    public function test_opening_the_news_downloads_when_nothing_is_stored(): void
    {
        $this->answers = ['post-1'];

        $this->assertNotFalse($this->news()->getLatest(1));
        Http::assertSentCount(1);
    }

    public function test_a_failed_download_is_not_repeated_on_every_page(): void
    {
        $this->answers = [500, 'post-1'];

        foreach (range(1, 5) as $page) {
            $this->loadPage(1);
        }
        $this->assertFalse($this->news()->getLatest(1), 'opening the news does not wait for it either');
        Http::assertSentCount(1);

        $this->travelTo(now()->addMinutes(16));
        $this->loadPage(1);
        Http::assertSentCount(2);
        $this->assertTrue($this->news()->hasNews(1));
    }

    public function test_a_failed_refresh_keeps_the_stored_news(): void
    {
        $this->answers = ['post-1', 500];
        $this->loadPage(1);

        $this->travelTo(now()->addHours(7));
        $this->loadPage(1);

        Http::assertSentCount(2);
        $this->assertSame('post-1', (string) $this->news()->getLatest(1)->channel->item[0]->guid);
    }

    public function test_an_answer_without_news_items_counts_as_a_failure(): void
    {
        $this->answers = ['post-1', ''];
        $this->loadPage(1);

        $this->travelTo(now()->addHours(7));
        $this->loadPage(1);

        $this->assertTrue($this->news()->hasNews(1), 'post-1 is still there');
    }

    public function test_news_switched_off_in_the_config_asks_nobody(): void
    {
        $_ENV['LEAN_NEWS_ENABLED'] = $_SERVER['LEAN_NEWS_ENABLED'] = 'false';
        $this->answers = ['post-1'];

        $this->loadPage(1);

        $this->assertFalse($this->news()->hasNews(1));
        $this->assertFalse($this->news()->getLatest(1));
        Http::assertNothingSent();
    }

    /** Without internet the panel says so; it used to loop over the message and answer with an error page. */
    public function test_the_panel_shows_the_message_when_there_is_no_feed(): void
    {
        $html = view('notifications::partials.latestNews', ['rss' => 'Could not connect to news server'])->render();

        $this->assertStringContainsString('Could not connect to news server', $html);
    }

    /** A new service per call: nothing may depend on state kept from an earlier request. */
    private function news(): News
    {
        return new News($this->make(Setting::class, [
            'getSetting' => fn ($key, $default = false) => $this->settings[$key] ?? $default,
            'saveSetting' => function ($key, $value): bool {
                $this->settings[$key] = $value;

                return true;
            },
        ]));
    }

    private function loadPage(int $userId): void
    {
        $this->news()->hasNews($userId);
        $this->finishRequest();
    }

    /** Runs what was left for after the response. */
    private function finishRequest(): void
    {
        $this->app->terminate();
        (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->setValue($this->app, []);
    }

    private function feed(string $guid): string
    {
        $item = $guid === '' ? '' : '<item><title>News</title><guid>'.$guid.'</guid></item>';

        return '<?xml version="1.0"?><rss version="2.0"><channel><title>Leantime</title>'.$item.'</channel></rss>';
    }
}
