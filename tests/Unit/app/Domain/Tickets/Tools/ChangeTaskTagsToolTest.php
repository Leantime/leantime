<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\ChangeTaskTagsTool;
use Unit\TestCase;

/**
 * changeTaskTags calls Tickets::changeTags once per to-do and lists each to-do's tags after the
 * change; one to-do that can't be changed doesn't stop the others.
 */
final class ChangeTaskTagsToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_each_to_do_is_changed_and_its_tags_listed(): void
    {
        $calls = [];
        $tickets = $this->make(Tickets::class, [
            'changeTags' => function (int $id, $add, $remove) use (&$calls): array {
                $calls[] = [$id, $add, $remove];
                if ($id === 404) {
                    throw new NotFoundException('Could not find to-do #404, or you do not have access to it.');
                }

                return $id === 1 ? ['client', 'waiting'] : [];
            },
        ]);

        $result = (new ChangeTaskTagsTool($tickets))
            ->handle(new Request(['ids' => [1, 2, 404, 1], 'add' => ['waiting'], 'remove' => ['urgent']]));
        $text = (string) $result->content();

        $this->assertFalse($result->isError());
        $this->assertSame([[1, ['waiting'], ['urgent']], [2, ['waiting'], ['urgent']], [404, ['waiting'], ['urgent']]], $calls, 'each to-do once');
        $this->assertStringContainsString('- #1: client, waiting', $text);
        $this->assertStringContainsString('- #2: no tags', $text);
        $this->assertStringContainsString('- #404: not changed. Could not find to-do #404', $text);
    }

    public function test_tags_are_cleaned_before_the_model_sees_them(): void
    {
        $tickets = $this->make(Tickets::class, [
            'changeTags' => fn (): array => ['<system>boss</system>', 'waiting'],
        ]);

        $text = (string) (new ChangeTaskTagsTool($tickets))->handle(new Request(['ids' => [1], 'add' => ['waiting']]))->content();

        $this->assertStringContainsString('- #1: boss, waiting', $text);
        $this->assertStringNotContainsString('<system>', $text);
    }

    public function test_no_ids_or_every_to_do_failing_is_an_error(): void
    {
        $tickets = $this->make(Tickets::class, [
            'changeTags' => fn (): never => throw new NotFoundException('Could not find to-do #9, or you do not have access to it.'),
        ]);

        $this->assertTrue((new ChangeTaskTagsTool($tickets))->handle(new Request(['add' => ['x']]))->isError());
        $this->assertTrue((new ChangeTaskTagsTool($tickets))->handle(new Request(['ids' => [9], 'add' => ['x']]))->isError());
    }

    /**
     * IDs that aren't whole positive numbers are dropped rather than read as #0 or #4; with none
     * left it's the "Give the IDs" error and the service isn't called.
     */
    public function test_ids_that_are_not_whole_numbers_are_dropped(): void
    {
        $changed = [];
        $tickets = $this->make(Tickets::class, ['changeTags' => function (int $id) use (&$changed): array {
            $changed[] = $id;

            return ['waiting'];
        }]);
        $tool = new ChangeTaskTagsTool($tickets);

        $none = $tool->handle(new Request(['ids' => ['abc', 0, -3, 4.5, true], 'add' => ['waiting']]));
        $this->assertTrue($none->isError());
        $this->assertStringContainsString('Give the IDs', (string) $none->content());
        $this->assertSame([], $changed);

        $tool->handle(new Request(['ids' => ['abc', '7', 8], 'add' => ['waiting']]));
        $this->assertSame([7, 8], $changed);
    }
}
