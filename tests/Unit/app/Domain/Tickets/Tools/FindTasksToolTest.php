<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\FindTasksTool;
use Unit\TestCase;

/**
 * findTasks passes the milestone and overdue filters on to Tickets::getAll(), which applies the
 * app's overdue rule, so a clean-up can ask for a milestone's leftovers or overdue to-dos in one call.
 */
final class FindTasksToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Runs the tool and returns the criteria it gave getAll(), or the error text.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|string
     */
    private function criteriaFor(array $arguments): array|string
    {
        $criteria = null;
        $tickets = $this->make(Tickets::class, [
            'getAll' => function ($searchCriteria) use (&$criteria): array {
                $criteria = $searchCriteria;

                return [];
            },
        ]);

        $response = (new FindTasksTool($tickets))->handle(new Request($arguments));

        return $response->isError() ? (string) $response->content() : $criteria;
    }

    public function test_milestone_and_overdue_reach_the_search(): void
    {
        $criteria = $this->criteriaFor(['milestoneId' => 14209, 'overdue' => true]);
        $this->assertSame('14209', $criteria['milestone']);
        $this->assertTrue($criteria['overdue']);

        $this->assertSame('0', $this->criteriaFor(['milestoneId' => 0])['milestone'], '0 is to-dos in no milestone');

        $plain = $this->criteriaFor([]);
        $this->assertArrayNotHasKey('milestone', $plain);
        $this->assertArrayNotHasKey('overdue', $plain);
    }

    public function test_a_milestone_id_that_is_no_id_is_refused(): void
    {
        foreach (['abc', -3, true, 1.5] as $bad) {
            $this->assertStringContainsString('milestoneId must be a milestone ID', $this->criteriaFor(['milestoneId' => $bad]), json_encode($bad));
        }
    }
}
