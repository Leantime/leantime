<?php

namespace Unit\app\Domain\Sprints\Controllers;

use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Sprints\Controllers\EditSprint;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving a sprint with a date Leantime can't read: the window comes back with what was typed and
 * a message that names the field.
 */
final class EditSprintDatesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $assigned = [];

    /** @var list<string> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();

        $_GET = [];
        session([
            'userdata.id' => 1,
            'currentProject' => 1,
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'm/d/Y',
            'usersettings.time_format' => 'h:i A',
        ]);
    }

    private function save(string $first, string $last, \Throwable $refusal): void
    {
        $sprints = $this->createMock(SprintService::class);
        $sprints->method('addSprint')->willThrowException($refusal);

        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $tpl->method('setNotification')->willReturnCallback(function (string $message): void {
            $this->messages[] = $message;
        });
        $tpl->method('displayPartial')->willReturn(new Response(''));

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(EditSprint::class))->newInstanceWithoutConstructor();
        foreach (['tpl' => $tpl, 'language' => $language, 'sprintService' => $sprints, 'projectService' => $this->createMock(Projects::class)] as $property => $value) {
            (new \ReflectionProperty(EditSprint::class, $property))->setValue($controller, $value);
        }

        $controller->post(['name' => 'Sprint 1', 'projectId' => '1', 'startDate' => $first, 'endDate' => $last]);
    }

    /** @return array<string, array{0: string}> */
    public static function unreadableDates(): array
    {
        return ['words' => ['next monday'], 'another format' => ['31.12.2026'], 'a day that does not exist' => ['02/30/2026'], 'the same, as YYYY-MM-DD' => ['2026-02-30']];
    }

    /**
     * @dataProvider unreadableDates
     */
    public function test_an_unreadable_date_stays_as_typed_and_the_message_names_its_field(string $typed): void
    {
        $this->save($typed, '12/14/2026', ValidationException::withMessages(['startDate' => 'Refused.']));

        $this->assertSame(['startDate' => $typed], $this->assigned['unreadableDates']);
        $this->assertStringStartsWith('2026-12-14', $this->assigned['sprint']->endDate);
        $this->assertSame(['label.first_day: notification.import_cell_invalid_date'], $this->messages);
    }

    public function test_an_empty_date_keeps_the_message_and_the_other_date(): void
    {
        $this->save('12/01/2026', '', new MissingParameterException('First day and last day are required'));

        $this->assertStringStartsWith('2026-12-01', $this->assigned['sprint']->startDate);
        $this->assertSame('', $this->assigned['sprint']->endDate);
        $this->assertSame(['First day and last day are required'], $this->messages);
    }
}
