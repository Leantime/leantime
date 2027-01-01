<?php

namespace Unit\app\Domain\Goalcanvas\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Goalcanvas\Controllers\CopyBoard;
use Leantime\Domain\Goalcanvas\Controllers\MergeBoard;
use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Copy and Merge in the goal board menu open a dialog, and the dialog acts on the board it was opened
 * for: its id and project, not whichever project or board the session holds by the time it is saved.
 */
class CopyAndMergeBoardTest extends TestCase
{
    private GoalcanvasService&MockObject $goals;

    /** @var list<string> */
    private array $notes = [];

    protected function setUp(): void
    {
        parent::setUp();

        defined('BASE_URL') || define('BASE_URL', 'http://localhost');
        session(['currentProject' => 99, 'userdata.id' => 5]);

        $this->goals = $this->createMock(GoalcanvasService::class);
        $this->goals->method('getSingleCanvas')->willReturnCallback(
            fn ($id): array|false => $id === 7 ? ['id' => 7, 'title' => 'Reach', 'projectId' => 3] : false
        );
        $this->goals->method('getGoalBoards')->with(3)->willReturn([
            ['id' => 7, 'title' => 'Reach', 'boxItems' => 2],
            ['id' => 8, 'title' => 'Growth', 'boxItems' => 0],
        ]);
        $this->goals->method('hasGoalBoardNamed')->willReturnCallback(
            fn (int $projectId, string $title): bool => $projectId === 3 && $title === 'Growth'
        );
    }

    public function test_the_menu_links_to_both_dialogs(): void
    {
        $menu = (string) file_get_contents(APP_ROOT.'/app/Domain/Goalcanvas/Templates/showCanvas.blade.php');

        $this->assertStringContainsString('#/goalcanvas/copyBoard/{{ $currentCanvas }}', $menu);
        $this->assertStringContainsString('#/goalcanvas/mergeBoard/{{ $currentCanvas }}', $menu);
    }

    public function test_a_board_is_copied_within_its_own_project(): void
    {
        $this->goals->expects($this->once())->method('copyGoalBoard')->with(7, 3, 5, 'Copy of Reach')->willReturn(12);

        $response = $this->controller(CopyBoard::class)->post(['id' => '7', 'title' => ' Copy of Reach ']);

        $this->assertStringEndsWith('/goalcanvas/showCanvas/12?projectId=3', (string) $response->headers->get('Location'));
        $this->assertSame(['notification.board_copied'], $this->notes);
    }

    /**
     * @dataProvider refusedTitles
     */
    public function test_a_copy_needs_a_new_name(string $title, string $note): void
    {
        $this->goals->expects($this->never())->method('copyGoalBoard');

        $this->controller(CopyBoard::class)->post(['id' => '7', 'title' => $title]);

        $this->assertSame([$note], $this->notes);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedTitles(): array
    {
        return [
            'empty' => ['  ', 'notification.please_enter_title'],
            'taken' => ['Growth', 'notification.board_exists'],
        ];
    }

    public function test_the_other_boards_goals_go_into_this_board(): void
    {
        $this->goals->expects($this->once())->method('mergeGoalBoard')->with(7, 8)->willReturn(true);

        $response = $this->controller(MergeBoard::class)->post(['id' => '7', 'sourceBoard' => '8']);

        $this->assertStringEndsWith('/goalcanvas/showCanvas/7?projectId=3', (string) $response->headers->get('Location'));
        $this->assertSame(['notification.board_merged'], $this->notes);
    }

    /**
     * @dataProvider refusedSources
     */
    public function test_only_another_board_of_the_project_can_be_merged(array $source): void
    {
        $this->goals->expects($this->never())->method('mergeGoalBoard');

        $this->controller(MergeBoard::class)->post(['id' => '7'] + $source);

        $this->assertSame(['notification.merge_error'], $this->notes);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function refusedSources(): array
    {
        return [
            'the board itself' => [['sourceBoard' => '7']],
            'a board of another project' => [['sourceBoard' => '40']],
            'none' => [[]],
        ];
    }

    public function test_an_unknown_board_is_not_found(): void
    {
        $this->goals->expects($this->never())->method('copyGoalBoard');
        $this->goals->expects($this->never())->method('mergeGoalBoard');

        foreach ([CopyBoard::class, MergeBoard::class] as $controller) {
            $this->assertSame(404, $this->controller($controller)->get(['id' => '40'])->getStatusCode());
            $this->assertSame(404, $this->controller($controller)->post(['id' => '40'])->getStatusCode());
        }
    }

    /**
     * The session holds project 99, for example because another tab switched to it. The board is in project 3.
     */
    public function test_the_dialogs_ask_for_the_right_in_the_boards_own_project(): void
    {
        foreach ([CopyBoard::class => GoalcanvasPermissions::CREATE, MergeBoard::class => GoalcanvasPermissions::EDIT] as $controller => $right) {
            $attribute = (new \ReflectionMethod($controller, 'get'))->getAttributes(RequiresPermission::class)[0]->newInstance();
            $this->assertTrue($attribute->entityScoped, 'The check before the method would use the session\'s project.');

            foreach ([3 => 200, 99 => 403] as $allowedIn => $status) {
                $permissions = $this->createMock(PermissionService::class);
                $permissions->method('currentUserCan')->willReturnCallback(
                    fn (string $asked, ?int $projectId = null): bool => $asked === $right && $projectId === $allowedIn
                );
                app()->instance(PermissionService::class, $permissions);

                $this->assertSame($status, $this->controller($controller)->get(['id' => '7'])->getStatusCode());
            }
        }
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function controller(string $class): object
    {
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);
        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $note): void {
            $this->notes[] = $note;
        });
        $tpl->method('display')->willReturnCallback(fn ($template, $layout = 'app', $responseCode = 200): Response => new Response('', $responseCode));
        $tpl->method('displayPartial')->willReturnCallback(fn ($template, $responseCode = 200): Response => new Response('', $responseCode));

        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach (['tpl' => $tpl, 'language' => $language] as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }
        $controller->init($this->goals);

        return $controller;
    }
}
