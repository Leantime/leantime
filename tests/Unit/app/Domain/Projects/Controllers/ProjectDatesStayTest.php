<?php

namespace Unit\app\Domain\Projects\Controllers;

use Carbon\CarbonImmutable;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\ShowProject;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving a project's settings moves its dates only when someone picks another day, also when the
 * person who saves is in another timezone than the one who set them.
 */
final class ProjectDatesStayTest extends TestCase
{
    /** January 5, set in New York, as the service returns it. */
    private const STORED = '2027-01-05T05:00:00Z';

    protected function tearDown(): void
    {
        $_POST = [];
        session()->forget(['usersettings.timezone', 'usersettings.date_format', 'usersettings.time_format']);
        app()->forgetInstance(DateTimeHelper::class);
        parent::tearDown();
    }

    /** @dataProvider days */
    public function test_a_day_moves_only_when_it_is_changed(?string $typed, string $saved): void
    {
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/projects/showProject/8');
        }
        session([
            'userdata.id' => 5, 'userdata.role' => 'owner', 'userdata.name' => 'Ada', 'currentProject' => 8,
            'usersettings.timezone' => 'America/Los_Angeles', 'usersettings.date_format' => 'm/d/Y', 'usersettings.time_format' => 'h:i A',
        ]);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('America/Los_Angeles', 'en_US', 'm/d/Y', 'h:i A'));
        $this->assertSame('01/04/2027', format(self::STORED)->date(), 'the day the page shows in Los Angeles');

        $_POST = [
            'save' => 'Save', 'name' => 'Book fair', 'details' => '', 'clientId' => '1', 'projectState' => '0', 'start' => $typed, 'end' => $typed,
            'hourBudget' => '0', 'dollarBudget' => '0', 'globalProjectUserAccess' => 'restricted', 'type' => 'project',
        ];

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturn(['id' => 8, 'type' => 'project', 'parent' => 0, 'hourBudget' => 0, 'dollarBudget' => 0, 'start' => self::STORED, 'end' => self::STORED]);
        $projects->method('isUserAssignedToProject')->willReturn(true);
        $projects->expects($this->once())->method('editProjectAndNotify')
            ->with($this->callback(function (array $values) use ($saved): bool {
                $this->assertSame([$saved, $saved], [$values['start'], $values['end']]);

                return true;
            }));

        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($projects, $this->createMock(Tickets::class), $this->createMock(Clients::class));
        $controller->post(['id' => '8']);
    }

    /** @return array<string, array{?string, string}> */
    public static function days(): array
    {
        return [
            'not changed' => ['01/04/2027', '2027-01-05 05:00:00'],
            'another day' => ['01/12/2027', '2027-01-12 08:00:00'],
            'cleared' => [null, ''],
        ];
    }
}
