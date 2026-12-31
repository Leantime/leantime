<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Services\TimelineViewSettings;
use Unit\TestCase;

final class TimelineViewSettingsTest extends TestCase
{
    /** @var array<string, string> */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'readonly', 'name' => 'Reader']]);
    }

    public function test_without_settings_the_timeline_is_as_it_was(): void
    {
        foreach ([false, null, '', 'not json', '"text"', 42] as $stored) {
            $this->assertSame(['show' => 'milestones', 'finished' => true, 'lines' => true], TimelineViewSettings::resolve($stored));
        }

        $this->assertSame('milestones', TimelineViewSettings::resolve('{"show":"everything"}')['show']);
    }

    public function test_a_choice_is_kept_for_the_project_and_starts_the_next_one(): void
    {
        $settings = $this->settings();

        $this->assertTrue($settings->saveForCurrentUser(3, 'subtasks', false, false));

        $this->assertSame(['show' => 'subtasks', 'finished' => false, 'lines' => false, 'chosen' => true], $settings->getForCurrentUser(3));
        $this->assertSame(['show' => 'subtasks', 'finished' => false, 'lines' => false, 'chosen' => false], $settings->getForCurrentUser(4));
    }

    public function test_a_start_for_one_project_leaves_the_others_alone(): void
    {
        $settings = $this->settings();
        $settings->saveForCurrentUser(3, 'todos', true, true, false);

        $this->assertSame('todos', $settings->getForCurrentUser(3)['show']);
        $this->assertSame('milestones', $settings->getForCurrentUser(4)['show']);
    }

    public function test_nothing_is_saved_without_access_or_a_project(): void
    {
        foreach ([[3, false, AuthorizationException::class], [0, true, ValidationException::class]] as [$projectId, $allowed, $expected]) {
            try {
                $this->settings($allowed)->saveForCurrentUser($projectId, 'todos', true, true);
                $this->fail('Expected '.$expected);
            } catch (AuthorizationException|ValidationException $exception) {
                $this->assertInstanceOf($expected, $exception);
            }
        }

        $this->assertSame([], $this->stored);
    }

    public function test_rows_follow_the_settings(): void
    {
        $rows = [
            (object) ['id' => 1, 'type' => 'milestone', 'status' => 3],
            (object) ['id' => 2, 'type' => 'task', 'status' => 0],
            (object) ['id' => 3, 'type' => 'subtask', 'status' => 3],
            (object) ['id' => 4, 'type' => 'bug', 'status' => 99],
        ];
        $labels = [0 => ['statusType' => 'DONE'], 3 => ['statusType' => 'NEW']];
        $ids = fn (string $show, bool $finished): array => array_column(TimelineViewSettings::visibleRows($rows, ['show' => $show, 'finished' => $finished, 'lines' => true], $labels), 'id');

        $this->assertSame([1, 2, 3, 4], $ids('subtasks', true));
        $this->assertSame([1, 2, 4], $ids('todos', true));
        $this->assertSame([1, 4], $ids('todos', false));
        $this->assertSame([1, 3, 4], $ids('subtasks', false), 'A status without a label is not finished');
    }

    private function settings(bool $allowed = true): TimelineViewSettings
    {
        $service = $this->createMock(SettingService::class);
        $service->method('getSetting')->willReturnCallback(fn (string $key) => $this->stored[$key] ?? false);
        $service->method('saveSetting')->willReturnCallback(function (string $key, $value): bool {
            $this->stored[$key] = $value;

            return true;
        });

        $permissions = $this->createMock(PermissionService::class);
        if (! $allowed) {
            $permissions->method('authorize')->willThrowException(new AuthorizationException('denied'));
        }

        $settings = new TimelineViewSettings($service);
        $settings->setPermissionService($permissions);

        return $settings;
    }
}
