<?php

namespace Unit\app\Domain\Logicmodelcanvas\Controllers;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\ContentTemplates\Services\ContentTemplateRegistry;
use Leantime\Domain\Logicmodelcanvas\Controllers\EditCanvasItem;
use Leantime\Domain\Logicmodelcanvas\Repositories\Logicmodelcanvas;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * Saving a Logic Model item keeps its Target and Current numbers and its two texts ("Why this
 * matters", "Starting picture"), or stores the ones the window sends, for new items too. Runs the real controller, service and repository on a small database.
 */
final class EditCanvasItemNumbersTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TEXT = "Reading & writing opens doors.\n\"I can read!\" isn't small.";

    private SQLiteConnection $db;

    /** @var array<int, array{string, string}> Messages the person gets, the last one is shown. */
    private array $notifications = [];

    /** @var array<string, mixed> What the window gets when it is shown again. */
    private array $shown = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        session(['userdata.id' => 1, 'userdata.name' => 'Ana']);

        $this->db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->db->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, type TEXT, projectId INTEGER)');
        $this->db->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, canvasId INTEGER, box, title, description, assumptions, data, conclusion, status, relates, milestoneId, kpi, data1, startDate, endDate, setting, metricType, startValue, currentValue, endValue, impact, effort, probability, "action", assignedTo, parent, tags, why_this_matters, starting_picture, author, created, modified)');
        $this->db->table('zp_canvas')->insert(['id' => 2, 'type' => 'logicmodelcanvas', 'projectId' => 7]);
        $this->db->table('zp_canvas_items')->insert(['id' => 5, 'canvasId' => 2, 'box' => 'lm_outputs', 'description' => 'Books given out', 'status' => 'status_draft', 'startValue' => 10, 'currentValue' => 22.5, 'endValue' => 100, 'impact' => 2, 'tags' => 'grant']);
    }

    public function test_saving_without_changing_the_numbers_keeps_them(): void
    {
        $this->save(['description' => 'Books given to families', 'currentValue' => '22.50', 'endValue' => '100.00']);

        $item = $this->item();
        $this->assertSame('Books given to families', $item['description']);
        $this->assertEquals([10, 22.5, 100], [$item['startValue'], $item['currentValue'], $item['endValue']]);
        $this->assertSame('grant', $item['tags']);
    }

    /** @dataProvider changedNumbers */
    public function test_changed_numbers_are_stored(string $sent, float $stored): void
    {
        $this->save(['currentValue' => $sent, 'endValue' => '250']);

        $this->assertEquals([$stored, 250], [$this->item()['currentValue'], $this->item()['endValue']]);
        $this->assertSame('success', end($this->notifications)[1]);
    }

    /** @return array<string, array{string, float}> */
    public static function changedNumbers(): array
    {
        return ['whole' => ['30', 30], 'decimal' => ['1234.56', 1234.56], 'below one' => ['0.5', 0.5], 'zero' => ['0', 0], 'negative' => ['-3.25', -3.25], 'exponent, which a number field allows' => ['1e3', 1000], 'the largest' => ['99999999.99', 99999999.99]];
    }

    /** @dataProvider blanks */
    public function test_emptied_numbers_become_empty_not_zero(?string $blank): void
    {
        $this->save(['currentValue' => $blank, 'endValue' => $blank]);

        $this->assertNull($this->item()['currentValue']);
        $this->assertNull($this->item()['endValue']);
        $this->assertEquals(10, $this->item()['startValue']);
    }

    /** @return array<string, array{?string}> A blank field arrives as null, or as '' without the middleware. */
    public static function blanks(): array
    {
        return ['null' => [null], 'empty text' => ['']];
    }

    public function test_a_window_without_the_number_fields_keeps_the_numbers(): void
    {
        $this->save(['impact' => '3']);

        $item = $this->item();
        $this->assertEquals([10, 22.5, 100, 3], [$item['startValue'], $item['currentValue'], $item['endValue'], $item['impact']]);
    }

    public function test_one_number_alone_leaves_the_other(): void
    {
        $this->save(['currentValue' => '40']);

        $this->assertEquals([40, 100], [$this->item()['currentValue'], $this->item()['endValue']]);
    }

    /** @dataProvider numbersThatCannotBeStored */
    public function test_a_number_that_cannot_be_stored_keeps_the_old_one_and_says_so(string $sent): void
    {
        $this->save(['description' => 'Books given to families', 'currentValue' => $sent, 'endValue' => '250']);

        $this->assertEquals([22.5, 250], [$this->item()['currentValue'], $this->item()['endValue']]);
        $this->assertSame('Books given to families', $this->item()['description']);
        $this->assertSame(['logicmodel.notification.number_not_saved', 'error'], end($this->notifications));
    }

    /** @return array<string, array{string}> */
    public static function numbersThatCannotBeStored(): array
    {
        // The database would store 1, 0 and its largest number instead.
        return ['thousands separator' => ['1,234.50'], 'text' => ['many'], 'too large' => ['250000000'], 'rounds up to too large' => ['99999999.995'], 'too small' => ['-100000000'], 'infinite' => ['1e309']];
    }

    public function test_the_two_texts_are_stored_as_typed(): void
    {
        $this->save(['why_this_matters' => self::TEXT, 'starting_picture' => 'Half the shelves are empty.']);

        $this->assertSame(self::TEXT, $this->item()['why_this_matters']);
        $this->assertSame('Half the shelves are empty.', $this->item()['starting_picture']);
    }

    public function test_a_save_without_the_texts_keeps_them(): void
    {
        $this->db->table('zp_canvas_items')->where('id', 5)->update(['why_this_matters' => self::TEXT, 'starting_picture' => 'Empty shelves']);

        $this->save(['description' => 'Books given to families']);

        $this->assertSame('Books given to families', $this->item()['description']);
        $this->assertSame([self::TEXT, 'Empty shelves'], [$this->item()['why_this_matters'], $this->item()['starting_picture']]);
    }

    public function test_an_emptied_text_is_removed(): void
    {
        $this->db->table('zp_canvas_items')->where('id', 5)->update(['why_this_matters' => self::TEXT, 'starting_picture' => 'Empty shelves']);

        $this->save(['why_this_matters' => null, 'starting_picture' => 'Empty shelves']);

        $this->assertSame(['', 'Empty shelves'], [$this->item()['why_this_matters'], $this->item()['starting_picture']]);
    }

    public function test_a_new_item_gets_everything_typed_in_its_window(): void
    {
        $this->create(['why_this_matters' => self::TEXT, 'starting_picture' => 'Empty shelves', 'impact' => '2', 'currentValue' => '22.5', 'endValue' => '100']);

        $item = $this->item(6);
        $this->assertSame(['Every child reads', 'lm_impact'], [$item['description'], $item['box']]);
        $this->assertSame([self::TEXT, 'Empty shelves'], [$item['why_this_matters'], $item['starting_picture']]);
        $this->assertEquals([2, 22.5, 100], [$item['impact'], $item['currentValue'], $item['endValue']]);
        $this->assertSame('success', end($this->notifications)[1]);
    }

    public function test_a_new_item_without_these_fields_is_still_created(): void
    {
        $this->create([]);

        $item = $this->item(6);
        $this->assertSame('Every child reads', $item['description']);
        $this->assertSame([null, null, null], [$item['why_this_matters'], $item['currentValue'], $item['endValue']]);
        $this->assertSame('success', end($this->notifications)[1]);
    }

    /** @dataProvider blanks */
    public function test_a_new_item_with_blank_numbers_has_none_not_zero(?string $blank): void
    {
        $this->create(['impact' => null, 'currentValue' => $blank, 'endValue' => $blank]);

        $item = $this->item(6);
        $this->assertSame([null, null, null], [$item['impact'], $item['currentValue'], $item['endValue']]);
    }

    /** @dataProvider numbersThatCannotBeStored */
    public function test_a_new_item_with_a_number_that_cannot_be_stored_says_so(string $sent): void
    {
        $this->create(['currentValue' => $sent, 'endValue' => '250', 'why_this_matters' => self::TEXT]);

        $item = $this->item(6);
        $this->assertNull($item['currentValue']);
        $this->assertEquals(250, $item['endValue']);
        $this->assertSame(self::TEXT, $item['why_this_matters']);
        $this->assertSame(['logicmodel.notification.number_not_saved', 'error'], end($this->notifications));
    }

    public function test_an_item_without_a_title_is_not_created_and_only_asks_for_one(): void
    {
        $this->create(['description' => '', 'currentValue' => 'many']);

        $this->assertSame(1, $this->db->table('zp_canvas_items')->count());
        $this->assertSame([['notification.please_enter_title', 'error']], $this->notifications);
    }

    public function test_a_new_item_goes_to_the_board_its_window_was_opened_from(): void
    {
        $this->db->table('zp_canvas')->insert(['id' => 3, 'type' => 'logicmodelcanvas', 'projectId' => 7]);

        // Another tab opened board 2 since then, so that is the one in the session.
        $this->create(['canvasId' => '3']);

        $this->assertEquals(3, $this->item(6)['canvasId']);
        $this->assertSame(3, session('currentLOGICMODELCanvas'), 'the page shows the board with the new item');

        $this->create(['canvasId' => null]);
        $this->assertEquals(2, $this->item(7)['canvasId'], 'without a board, the one opened last');
    }

    public function test_a_new_item_without_a_title_keeps_what_was_typed(): void
    {
        $this->create(['description' => null, 'canvasId' => '3', 'conclusion' => '<p>Tutors & books</p>', 'why_this_matters' => self::TEXT, 'impact' => '2', 'status' => 'status_valid']);

        $shown = $this->shown['canvasItem'];
        $this->assertSame(['', '<p>Tutors & books</p>', self::TEXT, '2', 'status_valid', 'lm_impact'], [$shown['description'], $shown['conclusion'], $shown['why_this_matters'], $shown['impact'], $shown['status'], $shown['box']]);
        $this->assertSame(3, $this->shown['currentCanvas']);
    }

    public function test_an_item_whose_title_was_emptied_keeps_the_other_changes_in_the_window(): void
    {
        $this->save(['id' => '5', 'description' => null, 'conclusion' => 'New text', 'why_this_matters' => self::TEXT, 'endValue' => '300']);

        $shown = $this->shown['canvasItem'];
        $this->assertSame(['Books given out', 'New text', self::TEXT, '300'], [$shown['description'], $shown['conclusion'], $shown['why_this_matters'], $shown['endValue']]);
        $this->assertNull($this->item()['conclusion'], 'nothing is stored yet');
    }

    /** @param  array<string, ?string>  $fields  On top of what the window always sends. */
    private function create(array $fields): void
    {
        session(['currentLOGICMODELCanvas' => 2]);
        $params = $fields + ['box' => 'lm_impact', 'description' => 'Every child reads', 'itemId' => null];
        $_POST['description'] = $params['description'];

        try {
            $this->save($params);
        } finally {
            unset($_POST['description']);
        }
    }

    /** @param  array<string, ?string>  $fields  On top of what the window always sends. */
    private function save(array $fields): void
    {
        $repository = $this->make(BlueprintsRepository::class, [
            'connection' => $this->db,
            // The real one reads names from other tables.
            'getSingleCanvasItem' => fn (int $id): array => (array) $this->db->table('zp_canvas_items')->find($id),
        ]);
        $service = new BlueprintsService(
            $repository,
            $this->createMock(TemplateRegistry::class),
            $this->createMock(Language::class),
            $this->createMock(ContentTemplateRegistry::class),
            $this->createMock(ProjectModules::class),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn (): null => null, 'currentUserCan' => fn (): bool => true]));

        app()->instance(BlueprintsService::class, $service);
        foreach ([TicketService::class, ProjectService::class, CommentRepository::class] as $class) {
            app()->instance($class, $this->createMock($class));
        }
        app()->instance(Logicmodelcanvas::class, $this->makeEmpty(Logicmodelcanvas::class, ['getCanvasTypes' => fn (): array => ['lm_impact' => ['title' => 'Impact']]]));

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);
        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });

        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->shown[$name] = $value;
        });

        (new EditCanvasItem($this->createMock(IncomingRequest::class), $tpl, $language))->post($fields + [
            'changeItem' => '1', 'itemId' => '5', 'canvasId' => '2', 'box' => 'lm_outputs', 'description' => 'Books given out', 'status' => 'status_draft',
            'relates' => null, 'assumptions' => null, 'data' => null, 'conclusion' => null, 'milestoneId' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function item(int $id = 5): array
    {
        return (array) $this->db->table('zp_canvas_items')->find($id);
    }
}
