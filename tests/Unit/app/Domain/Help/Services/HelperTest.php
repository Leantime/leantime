<?php

namespace Unit\app\Domain\Help\Services;

use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * Unit tests for the onboarding / modal orchestration extracted from the
 * Help FirstLogin and ShowOnboardingDialog controllers into the Helper service.
 */
class HelperTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a Helper service with a stubbed Setting repository.
     */
    private function makeService(): Helper
    {
        return new Helper($this->make(Setting::class));
    }

    public function test_resolve_first_login_step_returns_end_step(): void
    {
        $step = $this->makeService()->resolveFirstLoginStep('end');

        $this->assertTrue($step['isEnd']);
        $this->assertSame('end', $step['key']);
        $this->assertNull($step['next']);
        $this->assertSame('help.firstLoginEnd', $step['template']);
    }

    public function test_handle_first_login_step_rejects_missing_step(): void
    {
        $result = $this->makeService()->handleFirstLoginStep([]);

        $this->assertFalse($result['valid']);
        $this->assertSame('', $result['next']);
    }

    public function test_handle_first_login_step_rejects_non_numeric_step(): void
    {
        $result = $this->makeService()->handleFirstLoginStep(['currentStep' => 'foo']);

        $this->assertFalse($result['valid']);
        $this->assertSame('', $result['next']);
    }

    public function test_handle_first_login_step_rejects_unknown_numeric_step(): void
    {
        $result = $this->makeService()->handleFirstLoginStep(['currentStep' => '999']);

        $this->assertFalse($result['valid']);
        $this->assertSame('', $result['next']);
    }

    public function test_get_helper_modal_by_route_returns_notfound_for_unknown_route(): void
    {
        $modal = $this->makeService()->getHelperModalByRoute('does.notExist');

        $this->assertSame('notfound', $modal['template']);
    }

    public function test_mark_modal_seen_for_module_sanitizes_and_records_session(): void
    {
        session()->forget('usersettings.modals');

        $template = $this->makeService()->markModalSeenForModule('<b>dashboard</b>');

        $expected = htmlspecialchars('<b>dashboard</b>');
        $this->assertSame($expected, $template);
        $this->assertSame(1, session('usersettings.modals.'.$expected));
    }

    public function test_core_registers_no_page_helper_modals(): void
    {
        // The per-page pop-ups were replaced by the help guide.
        $service = $this->makeService();

        $this->assertFalse($service->hasHelperModalForRoute('dashboard.home'));
        $this->assertFalse($service->hasHelperModalForRoute('tickets.showKanban'));
        $this->assertSame('notfound', $service->getHelperModalByRoute('dashboard.show')['template']);
    }

    public function test_first_login_is_pending_until_the_user_finishes_it(): void
    {
        $settings = $this->make(Setting::class, [
            'getSetting' => fn (string $key) => false,
        ]);

        $this->assertTrue((new Helper($settings))->isFirstLoginPending(5));
    }

    public function test_first_login_is_not_pending_once_finished(): void
    {
        $settings = $this->make(Setting::class, [
            'getSetting' => fn (string $key) => $key === 'user.5.firstLoginCompleted' ? true : false,
        ]);

        $this->assertFalse((new Helper($settings))->isFirstLoginPending(5));
    }

    public function test_first_login_is_not_pending_on_installs_that_finished_onboarding_before(): void
    {
        $settings = $this->make(Setting::class, [
            'getSetting' => fn (string $key) => $key === 'companysettings.completedOnboarding' ? 'true' : false,
        ]);

        $this->assertFalse((new Helper($settings))->isFirstLoginPending(5));
    }

    public function test_mark_modal_seen_for_route_unknown_route_marks_notfound(): void
    {
        session()->forget('usersettings.modals');

        $template = $this->makeService()->markModalSeenForRoute('does.notExist');

        $this->assertSame('notfound', $template);
        $this->assertSame(1, session('usersettings.modals.notfound'));
    }

    /**
     * The starter project holds only what the user adds. The onboarding emails and the
     * first-login step ask for one to-do; seeded to-dos, a milestone or a goal would put
     * work in front of the user that isn't theirs.
     */
    public function test_starter_project_is_created_empty_and_becomes_current(): void
    {
        $created = [];
        $current = null;
        $saved = [];
        $seeded = [];

        app()->instance(Projects::class, $this->make(Projects::class, [
            'createProject' => function ($values) use (&$created) {
                $created[] = $values;

                return 42;
            },
            'changeCurrentSessionProject' => function ($id) use (&$current) {
                $current = $id;

                return true;
            },
        ]));
        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'quickAddTicket' => function ($values) use (&$seeded) {
                $seeded[] = $values;
            },
            'quickAddMilestone' => function ($values) use (&$seeded) {
                $seeded[] = $values;
            },
        ]));
        app()->instance(Goalcanvas::class, $this->make(Goalcanvas::class, [
            'addCanvas' => function ($values) use (&$seeded) {
                $seeded[] = $values;
            },
            'createGoal' => function ($values) use (&$seeded) {
                $seeded[] = $values;
            },
        ]));

        $settings = $this->make(Setting::class, [
            'saveSetting' => function ($key, $value) use (&$saved) {
                $saved[$key] = $value;

                return true;
            },
        ]);

        (new Helper($settings))->createDefaultProject(7, 'owner');

        $this->assertCount(1, $created, 'One starter project');
        $this->assertSame([['id' => 7, 'projectRole' => '']], $created[0]['assignedUsers']);
        $this->assertSame([], $seeded, 'No to-dos, milestone or goal are seeded');
        $this->assertSame(42, $saved[sprintf(Projects::ONBOARDING_PROJECT_SETTING, 7)] ?? null);
        $this->assertSame(42, $current);
    }
}
