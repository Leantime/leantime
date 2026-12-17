<?php

namespace Unit\app\Domain\Help\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Help\Services\MyWorkBanner;
use PDO;
use Unit\TestCase;

/**
 * The My Work intro banner: shown on the first three visits, never on the first-login pop-up's
 * page load, and gone for good once closed. Its state is per user and survives sessions.
 */
class MyWorkBannerTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->getSchemaBuilder()->create('zp_settings', function ($table) {
            $table->string('key', 175)->primary();
            $table->text('value')->nullable();
        });

        session(['userdata.id' => 7]);
    }

    /** A new instance = a new request. */
    private function banner(bool $firstLoginPending = false): MyWorkBanner
    {
        $helper = $this->make(Helper::class, [
            'isFirstLoginPending' => fn (int $userId) => $firstLoginPending,
        ]);

        return new MyWorkBanner(new UiState($this->db), $helper);
    }

    public function test_rule_shows_for_the_first_three_visits_only(): void
    {
        $this->assertTrue(MyWorkBanner::shouldShow(0, false, false));
        $this->assertTrue(MyWorkBanner::shouldShow(2, false, false));
        $this->assertFalse(MyWorkBanner::shouldShow(3, false, false));
        $this->assertFalse(MyWorkBanner::shouldShow(10, false, false));
    }

    public function test_rule_hides_when_closed_or_during_first_login(): void
    {
        $this->assertFalse(MyWorkBanner::shouldShow(0, true, false));
        $this->assertFalse(MyWorkBanner::shouldShow(0, false, true));
    }

    public function test_banner_shows_on_visits_one_to_three_and_not_on_four(): void
    {
        $shown = [];
        for ($visit = 1; $visit <= 4; $visit++) {
            $banner = $this->banner();
            $shown[$visit] = $banner->shouldShowFor(7);
            if ($shown[$visit]) {
                $banner->recordVisit();
            }
        }

        $this->assertSame([1 => true, 2 => true, 3 => true, 4 => false], $shown);
    }

    public function test_visits_are_stored_per_user_and_stop_counting_at_the_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->banner()->recordVisit();
        }

        $this->assertSame((string) MyWorkBanner::MAX_VISITS, $this->db->table('zp_settings')
            ->where('key', 'usersetting.7.ui.'.MyWorkBanner::VISITS_STATE)->value('value'));
    }

    public function test_closing_hides_it_for_good(): void
    {
        $this->assertTrue($this->banner()->shouldShowFor(7));

        $this->banner()->hide();

        $this->assertFalse($this->banner()->shouldShowFor(7));
        $this->assertTrue($this->banner()->isHidden());
    }

    public function test_not_shown_on_the_first_login_page_load_and_that_load_does_not_count(): void
    {
        $this->assertFalse($this->banner(firstLoginPending: true)->shouldShowFor(7));
        $this->assertSame(0, $this->banner()->visits());
        $this->assertTrue($this->banner()->shouldShowFor(7));
    }

    public function test_one_users_state_does_not_affect_another(): void
    {
        $this->banner()->hide();

        session(['userdata.id' => 8]);

        $this->assertTrue($this->banner()->shouldShowFor(8));
    }

    public function test_no_banner_without_a_user(): void
    {
        $this->assertFalse($this->banner()->shouldShowFor(0));
    }
}
