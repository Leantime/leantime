<?php

namespace Acceptance;

use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Install;

/**
 * JSON-RPC contract for logging general work: time on no to-do, sent as ticket id -1.
 *
 * Separate from BearerApiCest because it writes time entries: TimesheetCest expects to create the
 * first one (id 1), and tests/Acceptance/API runs before it. This file sorts after it.
 */
class TimesheetsRpcCest
{
    private string $bearerToken;

    public function _before(AcceptanceTester $I, Install $installPage): void
    {
        $installPage->install('test@leantime.io', 'Test123456!', 'John', 'Smith', 'Smith & Co');
    }

    #[Group('bearer-api')]
    public function anEditorLogsReadsAndDeletesTheirGeneralWork(AcceptanceTester $I): void
    {
        // An editor with no project at all: general work needs none.
        $editorId = (int) $I->haveInDatabase('zp_user', [
            'firstname' => 'Gene',
            'lastname' => 'Ral',
            'username' => 'general-work@leantime.io',
            'password' => 'x',
            'role' => '20',
            'status' => 'A',
            'createdOn' => date('Y-m-d H:i:s'),
        ]);
        $this->bearerToken = bin2hex(random_bytes(20));
        $I->haveInDatabase('zp_access_tokens', [
            'tokenable_type' => 'Leantime\\Domain\\Auth\\Services\\Auth',
            'tokenable_id' => $editorId,
            'name' => 'timesheets-rpc-cest',
            'token' => hash('sha256', $this->bearerToken),
            'abilities' => json_encode(['*']),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $time = ['dateString' => date('Y-m-d'), 'hours' => 1.5, 'kind' => 'GENERAL_BILLABLE', 'description' => 'general work contract'];

        $logged = $this->rpc($I, 'logTime', ['ticketId' => -1, 'params' => $time]);
        Assert::assertTrue($logged['result'] ?? false, 'general work must be logged: '.json_encode($logged));

        $entries = $this->rpc($I, 'pollForNewTimesheets', new \stdClass);
        Assert::assertCount(1, $entries['result'] ?? [], 'general work must show in the own timesheet: '.json_encode($entries));
        $entry = $entries['result'][0];
        Assert::assertSame('general work contract', $entry['description']);
        Assert::assertSame($editorId, (int) $entry['userId']);
        Assert::assertNull($entry['projectId']);

        $deleted = $this->rpc($I, 'deleteTime', ['id' => (int) $entry['id']]);
        Assert::assertTrue($deleted['result'] ?? false, 'own general work must be deletable: '.json_encode($deleted));

        foreach ([0, -2] as $notATodo) {
            $refused = $this->rpc($I, 'logTime', ['ticketId' => $notATodo, 'params' => $time]);
            Assert::assertSame(-32001, $refused['error']['code'] ?? null, "ticket id $notATodo must be refused: ".json_encode($refused));
        }
    }

    /** Call a Timesheets service method with the test's token and return the decoded response. */
    private function rpc(AcceptanceTester $I, string $method, array|\stdClass $params): array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer '.$this->bearerToken);
        $I->sendPost('/api/jsonrpc', json_encode([
            'jsonrpc' => '2.0',
            'method' => 'leantime.rpc.Timesheets.Timesheets.'.$method,
            'params' => $params,
            'id' => 1,
        ], JSON_THROW_ON_ERROR));
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();

        return json_decode($I->grabResponse(), true) ?? [];
    }
}
