<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\ShowProject;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Budget amounts typed in the project settings are saved whole, or asked for again.
 */
final class ShowProjectBudgetTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    public function test_amounts_with_separators_are_saved_whole(): void
    {
        $result = $this->save(['hourBudget' => '1.250,5', 'dollarBudget' => '$12,500']);

        $this->assertSame('1250.5', $result['saved']['hourBudget']);
        $this->assertSame(12500, $result['saved']['dollarBudget']);
        $this->assertSame('success', $result['message'][1]);
    }

    public function test_an_amount_that_cannot_be_read_is_asked_for_again_and_nothing_typed_is_lost(): void
    {
        $result = $this->save(['name' => 'New name', 'hourBudget' => '800', 'dollarBudget' => 'about 500']);

        $this->assertNull($result['saved']);
        $this->assertSame(['label.budget_cost: notification.import_cell_not_a_number', 'error'], $result['message']);
        $this->assertSame('New name', $result['shown']['project']['name']);
        $this->assertSame('800', $result['shown']['project']['hourBudget']);
        $this->assertSame('about 500', $result['shown']['project']['dollarBudget']);
    }

    /**
     * @dataProvider savedHours
     */
    public function test_hours_nobody_touched_stay_when_only_the_name_changes(string $savedHours): void
    {
        $result = $this->save(['name' => 'New name', 'hourBudget' => $savedHours, 'dollarBudget' => '2'], $savedHours);

        $this->assertSame('New name', $result['saved']['name']);
        $this->assertSame($savedHours, $result['saved']['hourBudget']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function savedHours(): array
    {
        return ['three decimals' => ['37.125'], 'text' => ['40 a month']];
    }

    public function test_newly_typed_hours_with_a_group_are_thousands(): void
    {
        $this->assertSame('12500', $this->save(['hourBudget' => '12.500', 'dollarBudget' => '2'], '37.125')['saved']['hourBudget']);
    }

    /**
     * @param  array<string, string>  $sent
     * @return array{saved: ?array<string, mixed>, message: array{string, string}, shown: array<string, mixed>}
     */
    private function save(array $sent, string $savedHours = '1'): array
    {
        session(['userdata.id' => 5, 'userdata.name' => 'Dana', 'userdata.role' => 'owner', 'currentProject' => 7]);
        $_POST = $sent + [
            'save' => '1', 'name' => 'Reading', 'details' => '', 'clientId' => '1', 'projectState' => '0',
            'globalProjectUserAccess' => 'restricted',
        ];

        $saved = null;
        $message = ['', ''];
        $shown = [];

        $projects = $this->createMock(Projects::class);
        $projects->method('isUserAssignedToProject')->willReturn(true);
        $projects->method('getProject')->willReturn(['id' => 7, 'name' => 'Reading', 'type' => 'project', 'hourBudget' => $savedHours, 'dollarBudget' => 2]);
        $projects->method('editProjectAndNotify')->willReturnCallback(function (array $values) use (&$saved): void {
            $saved = $values;
        });

        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$shown): void {
            $shown[$name] = $value;
        });
        $tpl->method('setNotification')->willReturnCallback(function (string $text, string $type) use (&$message): void {
            $message = [$text, $type];
        });
        $tpl->method('display')->willReturn(new Response);

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        foreach ([
            'tpl' => $tpl,
            'language' => $language,
            'projectService' => $projects,
            'clientService' => $this->createMock(Clients::class),
            'ticketService' => $this->createMock(Tickets::class),
        ] as $property => $value) {
            (new \ReflectionProperty(ShowProject::class, $property))->setValue($controller, $value);
        }
        $controller->post(['id' => '7']);

        return ['saved' => $saved, 'message' => $message, 'shown' => $shown];
    }
}
