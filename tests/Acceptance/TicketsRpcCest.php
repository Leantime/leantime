<?php

declare(strict_types=1);

namespace Acceptance;

use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Install;

/**
 * JSON-RPC contract for to-dos added as already finished: they count as finished that day, on
 * every database the acceptance tests run on.
 */
final class TicketsRpcCest
{
    private string $bearerToken;

    public function _before(AcceptanceTester $I, Install $installPage): void
    {
        $installPage->install('test@leantime.io', 'Test123456!', 'John', 'Smith', 'Smith & Co');
    }

    #[Group('bearer-api')]
    public function aTodoAddedAsDoneIsInTheStandup(AcceptanceTester $I): void
    {
        $projectId = (int) $I->grabFromDatabase('zp_projects', 'id', ['name' => 'My Project']);
        $this->bearerToken = bin2hex(random_bytes(20));
        $I->haveInDatabase('zp_access_tokens', [
            'tokenable_type' => 'Leantime\\Domain\\Auth\\Services\\Auth',
            'tokenable_id' => (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']),
            'name' => 'tickets-rpc-cest',
            'token' => hash('sha256', $this->bearerToken),
            'abilities' => json_encode(['*']),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $done = $this->addTodo($I, ['headline' => 'Added as done', 'projectId' => $projectId, 'status' => 0]);
        $open = $this->addTodo($I, ['headline' => 'Added as new', 'projectId' => $projectId, 'status' => 3]);

        $standup = $this->rpc($I, 'Standup.getStandup', ['projectId' => $projectId]);
        Assert::assertArrayNotHasKey('error', $standup, 'the standup must load: '.json_encode($standup));
        $finished = array_map(intval(...), array_column($standup['result']['done'], 'id'));
        Assert::assertContains($done, $finished, 'a to-do added as Done must be in the standup');
        Assert::assertNotContains($open, $finished, 'a to-do added as New is not finished');

        // Later tests share this project.
        foreach ([$done, $open] as $id) {
            $this->rpc($I, 'Tickets.delete', ['id' => $id]);
        }
    }

    /**
     * Add a to-do and return its id.
     *
     * @param  array<string, mixed>  $todo
     */
    private function addTodo(AcceptanceTester $I, array $todo): int
    {
        $added = $this->rpc($I, 'Tickets.quickAddTicket', ['params' => $todo]);
        Assert::assertIsInt($added['result'] ?? null, 'the to-do must be added: '.json_encode($added));

        return $added['result'];
    }

    /**
     * Call a service method of the Tickets domain with the test's token.
     *
     * @param  string  $method  Service and method, e.g. "Tickets.quickAddTicket".
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> The decoded response.
     */
    private function rpc(AcceptanceTester $I, string $method, array $params): array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer '.$this->bearerToken);
        $I->sendPost('/api/jsonrpc', json_encode([
            'jsonrpc' => '2.0',
            'method' => 'leantime.rpc.Tickets.'.$method,
            'params' => $params,
            'id' => 1,
        ], JSON_THROW_ON_ERROR));
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();

        return json_decode($I->grabResponse(), true) ?? [];
    }
}
