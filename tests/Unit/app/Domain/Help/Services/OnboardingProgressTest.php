<?php

namespace Unit\app\Domain\Help\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\OnboardingProgress;
use PDO;
use Unit\TestCase;

/**
 * "Getting started" in the help guide: who sees it, how each step and extra ticks itself, and
 * that a tick never goes away again.
 */
final class OnboardingProgressTest extends TestCase
{
    private const USER = 7;

    private Connection $db;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-17 12:00:00', 'UTC');

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $schema = $this->db->getSchemaBuilder();
        $schema->create('zp_settings', function (Blueprint $t): void {
            $t->string('key', 175)->primary();
            $t->text('value')->nullable();
        });
        $schema->create('zp_user', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('status')->nullable();
            $t->string('source')->nullable();
            $t->dateTime('createdOn')->nullable();
        });
        $schema->create('zp_tickets', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('projectId')->nullable();
            $t->string('type')->nullable();
            $t->integer('userId')->nullable();
            $t->string('editorId')->nullable();
            $t->integer('milestoneid')->nullable();
            $t->string('headline')->nullable();
            $t->dateTime('date')->nullable();
            $t->dateTime('editFrom')->nullable();
            $t->dateTime('editTo')->nullable();
        });
        $schema->create('zp_timesheets', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('userId')->nullable();
        });
        $schema->create('zp_punch_clock', function (Blueprint $t): void {
            $t->integer('id');
            $t->integer('userId');
            $t->integer('punchIn')->nullable();
        });
        $schema->create('zp_access_tokens', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('tokenable_type');
            $t->integer('tokenable_id');
            $t->string('name');
            $t->string('push_token')->nullable();
        });
        $schema->create('zp_canvas', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('projectId');
            $t->string('type');
        });
        $schema->create('zp_canvas_items', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('canvasId');
        });
        $schema->create('zp_relationuserproject', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('userId');
            $t->integer('projectId');
        });

        session(['userdata.id' => self::USER]);
        $this->db->table('zp_user')->insert(['id' => self::USER, 'createdOn' => '2026-12-10 09:00:00']);
        $this->db->table('zp_relationuserproject')->insert(['userId' => self::USER, 'projectId' => 1]);
    }

    /** A new instance = a new request. */
    private function line(): ?array
    {
        return (new OnboardingProgress($this->db, new UiState($this->db)))->forUser(self::USER, $this->now);
    }

    private function addTodo(array $values = []): int
    {
        return (int) $this->db->table('zp_tickets')->insertGetId(array_merge([
            'projectId' => 1,
            'type' => 'task',
            'userId' => self::USER,
            'editorId' => (string) self::USER,
            'milestoneid' => 0,
            'date' => '2026-12-11 10:00:00',
            'editFrom' => null,
        ], $values));
    }

    private function finishSteps(): void
    {
        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->addTodo(['editFrom' => '2026-12-19 00:00:00']);
        $this->db->table('zp_timesheets')->insert(['userId' => self::USER]);
    }

    private function setState(string $name, string $value): void
    {
        (new UiState($this->db))->set($name, $value);
    }

    public function test_existing_users_never_see_it(): void
    {
        $this->db->table('zp_user')->where('id', self::USER)->update(['createdOn' => '2026-11-01 09:00:00']);
        $this->assertNull($this->line());

        $this->db->table('zp_user')->where('id', self::USER)->update(['createdOn' => null]);
        $this->assertNull($this->line());
    }

    public function test_a_new_user_with_nothing_done_sees_three_open_steps(): void
    {
        $line = $this->line();

        $this->assertSame('steps', $line['stage']);
        $this->assertSame(['todo' => false, 'plan' => false, 'timer' => false], $line['steps']);
    }

    public function test_seeded_to_dos_and_milestones_do_not_count_as_added(): void
    {
        $this->db->table('zp_settings')->insert(['key' => 'user.7.onboardingProjectId', 'value' => '1']);
        $seedMilestone = $this->addTodo(['type' => 'milestone', 'headline' => '🚀 Getting Started', 'date' => '2026-12-10 09:00:05']);
        $this->addTodo(['milestoneid' => $seedMilestone, 'date' => '2026-12-10 09:00:06']);

        $this->assertFalse($this->line()['steps']['todo']);

        $this->addTodo(['date' => '2026-12-10 09:03:00']);
        $this->assertTrue($this->line()['steps']['todo']);
    }

    public function test_a_first_to_do_under_their_own_first_milestone_counts(): void
    {
        // A starter project made after #4272 has no seeded milestone.
        $this->db->table('zp_settings')->insert(['key' => 'user.7.onboardingProjectId', 'value' => '1']);
        $mine = $this->addTodo(['type' => 'milestone', 'headline' => 'Launch', 'date' => '2026-12-10 09:00:05']);
        $this->addTodo(['milestoneid' => $mine, 'date' => '2026-12-10 09:00:30']);

        $this->assertTrue($this->line()['steps']['todo']);
    }

    public function test_a_to_do_the_person_created_for_someone_else_counts(): void
    {
        $this->addTodo(['editorId' => '99', 'type' => 'subtask']);

        $this->assertTrue($this->line()['steps']['todo']);
    }

    public function test_a_to_do_someone_else_assigned_to_the_person_counts(): void
    {
        $this->addTodo(['userId' => 99, 'projectId' => 5]);

        $this->assertTrue($this->line()['steps']['todo']);
    }

    public function test_assigned_and_created_to_dos_add_up_without_counting_one_twice(): void
    {
        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->assertFalse($this->line()['steps']['plan'], 'one to-do that is both assigned to and created by the person');

        $this->addTodo(['editorId' => '99', 'editFrom' => '2026-12-18 09:00:00']);
        $this->assertTrue($this->line()['steps']['plan']);
    }

    /**
     * "Assigned or created" in one query can't use an index, and a step that is done isn't looked up
     * again.
     */
    public function test_the_checks_stay_small(): void
    {
        $ticketQueries = function (): array {
            $this->db->flushQueryLog();
            $this->db->enableQueryLog();
            $this->line();

            return array_values(array_filter(array_column($this->db->getQueryLog(), 'query'), fn ($sql): bool => str_contains($sql, '"zp_tickets"')));
        };

        $this->assertCount(4, $ticketQueries(), 'nothing yet: assigned and created, for two steps');
        foreach ($ticketQueries() as $sql) {
            $this->assertFalse(str_contains($sql, '"editorId"') && str_contains($sql, '"userId"') && ! str_contains($sql, 'zp_relationuserproject'), $sql);
            $this->assertStringContainsString('limit', $sql);
        }

        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->line();
        $this->assertSame([], $ticketQueries(), 'both steps are done and saved');
    }

    public function test_planning_needs_two_to_dos_with_a_work_start(): void
    {
        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->addTodo(['editFrom' => '0000-00-00 00:00:00']);
        $this->addTodo(['editFrom' => '1969-12-31 00:00:00']);
        $this->assertFalse($this->line()['steps']['plan']);

        $this->addTodo(['editFrom' => '2026-12-20 00:00:00']);
        $this->assertTrue($this->line()['steps']['plan']);
    }

    public function test_a_planned_milestone_does_not_count(): void
    {
        $this->addTodo(['editFrom' => '2026-12-18 09:00:00']);
        $this->addTodo(['type' => 'milestone', 'editFrom' => '2026-12-18 09:00:00']);

        $this->assertFalse($this->line()['steps']['plan']);
    }

    public function test_a_running_timer_or_logged_time_ticks_the_timer_step(): void
    {
        $this->db->table('zp_punch_clock')->insert(['id' => 5, 'userId' => self::USER, 'punchIn' => 1]);
        $this->assertTrue($this->line()['steps']['timer']);
    }

    public function test_logged_time_ticks_the_timer_step(): void
    {
        $this->db->table('zp_timesheets')->insert(['userId' => self::USER]);
        $this->assertTrue($this->line()['steps']['timer']);
    }

    public function test_a_done_step_stays_done(): void
    {
        $this->db->table('zp_punch_clock')->insert(['id' => 5, 'userId' => self::USER, 'punchIn' => 1]);
        $this->assertTrue($this->line()['steps']['timer']);

        // A timer stopped before a minute is deleted without a timesheet row.
        $this->db->table('zp_punch_clock')->delete();
        $this->assertTrue($this->line()['steps']['timer']);
    }

    public function test_all_steps_done_shows_the_extras(): void
    {
        $this->finishSteps();

        $line = $this->line();

        $this->assertSame('extras', $line['stage']);
        $this->assertSame(['app' => false, 'docs' => false], $line['extras']);
    }

    public function test_signing_in_from_the_phone_app_ticks_the_app(): void
    {
        $this->finishSteps();
        $type = 'Leantime\\Domain\\Auth\\Services\\Auth';
        $this->db->table('zp_access_tokens')->insert(['tokenable_type' => $type, 'tokenable_id' => self::USER, 'name' => 'personal-token']);
        $this->assertFalse($this->line()['extras']['app']);

        $this->db->table('zp_access_tokens')->insert(['tokenable_type' => $type, 'tokenable_id' => self::USER, 'name' => 'Leantime Mobile']);
        $this->assertTrue($this->line()['extras']['app']);
    }

    public function test_it_knows_who_uses_the_phone_app_at_any_time(): void
    {
        $this->db->table('zp_user')->where('id', self::USER)->update(['createdOn' => '2025-01-01 09:00:00']);
        $knows = fn (): bool => (new OnboardingProgress($this->db, new UiState($this->db)))->knowsApp(self::USER);
        $this->assertFalse($knows());

        $this->db->table('zp_access_tokens')->insert(['tokenable_type' => 'Leantime\\Domain\\Auth\\Services\\Auth', 'tokenable_id' => self::USER, 'name' => 'Leantime Mobile']);
        $this->assertTrue($knows(), 'an account from before too');
    }

    public function test_click_ticks_saved_by_the_page_count(): void
    {
        $this->finishSteps();
        $this->setState(OnboardingProgress::STATE_DONE.'docs', '1');

        $this->assertTrue($this->line()['extras']['docs']);
    }

    public function test_people_who_can_add_users_also_get_invite_a_teammate(): void
    {
        $this->finishSteps();
        $owner = fn (): ?array => (new OnboardingProgress($this->db, new UiState($this->db)))->forUser(self::USER, $this->now, true);

        $this->assertSame(['app', 'team', 'docs'], array_keys($owner()['extras']));
        $this->assertSame(['app', 'docs'], array_keys($this->line()['extras']), 'invited people: no team item');
        $this->assertFalse($owner()['extras']['team']);

        $this->db->table('zp_user')->insert(['id' => 98, 'status' => 'a', 'source' => 'api']);
        $this->assertFalse($owner()['extras']['team'], 'an API key is not a teammate');

        $this->db->table('zp_user')->insert(['id' => 99, 'status' => 'i']);
        $this->assertTrue($owner()['extras']['team'], 'an invited teammate counts');
    }

    public function test_only_the_steps_a_person_may_do_count(): void
    {
        $for = fn (array $only): ?array => (new OnboardingProgress($this->db, new UiState($this->db)))->forUser(self::USER, $this->now, false, $only);

        $this->assertSame(['timer' => false], $for(['timer'])['steps'] ?? null);
        $this->assertNull($for([]));
    }

    public function test_a_step_that_could_not_be_saved_is_not_done_yet(): void
    {
        $ui = $this->createMock(UiState::class);
        $ui->method('get')->willReturn(null);
        $ui->method('set')->willThrowException(new \RuntimeException('read-only database'));
        $this->addTodo();

        $this->assertFalse((new OnboardingProgress($this->db, $ui))->stepDone('todo', self::USER), 'and no error on the page');
    }

    public function test_it_goes_away_when_every_extra_is_done(): void
    {
        $this->finishSteps();
        foreach (OnboardingProgress::EXTRAS as $key) {
            $this->setState(OnboardingProgress::STATE_DONE.$key, '1');
        }

        $this->assertNull($this->line());
    }

    public function test_hide_hides_it_for_good(): void
    {
        $this->setState(OnboardingProgress::STATE_HIDDEN, '1');

        $this->assertNull($this->line());
    }
}
