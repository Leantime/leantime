<?php

declare(strict_types=1);

namespace Acceptance;

use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Install;

/**
 * JSON-RPC contract for questions in comments: a question stays open until the person it is for
 * replies, on every database the acceptance tests run on.
 */
final class CommentQuestionsRpcCest
{
    public function _before(AcceptanceTester $I, Install $installPage): void
    {
        $installPage->install('test@leantime.io', 'Test123456!', 'John', 'Smith', 'Smith & Co');
    }

    #[Group('bearer-api')]
    public function aQuestionIsAnsweredByThePersonItIsFor(AcceptanceTester $I): void
    {
        $projectId = (int) $I->grabFromDatabase('zp_projects', 'id', ['name' => 'My Project']);
        $askerId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $askedId = (int) $I->haveInDatabase('zp_user', [
            'firstname' => 'Ann',
            'lastname' => 'Swer',
            'username' => 'comment-questions@leantime.io',
            'password' => 'x',
            'role' => '20',
            'status' => 'A',
            'createdOn' => date('Y-m-d H:i:s'),
        ]);
        $I->haveInDatabase('zp_relationuserproject', ['userId' => $askedId, 'projectId' => $projectId, 'projectRole' => '']);
        $ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'To-do with a question',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $askerId,
            'date' => date('Y-m-d H:i:s'),
            'status' => 3,
        ]);
        $asker = $this->token($I, $askerId);
        $asked = $this->token($I, $askedId);

        $question = $this->comment($I, $asker, $ticketId, ['text' => 'Which paper do we use?', 'questionFor' => $askedId]);
        $I->seeInDatabase('zp_comment', ['id' => $question, 'status' => 'question']);

        $more = $this->comment($I, $asker, $ticketId, ['text' => 'For the menus.', 'father' => $question]);
        $I->seeInDatabase('zp_comment', ['id' => $question, 'status' => 'question']);

        $answer = $this->comment($I, $asked, $ticketId, ['text' => 'The thick one.', 'father' => $question]);
        $I->seeInDatabase('zp_comment', ['id' => $question, 'status' => 'answered']);

        // The to-do goes with the test, so its comments go too.
        foreach ([$answer, $more, $question] as $id) {
            $this->rpc($I, $asker, 'deleteComment', ['commentId' => $id]);
        }
    }

    /** Store an access token for a person and return it. */
    private function token(AcceptanceTester $I, int $userId): string
    {
        $token = bin2hex(random_bytes(20));
        $I->haveInDatabase('zp_access_tokens', [
            'tokenable_type' => 'Leantime\\Domain\\Auth\\Services\\Auth',
            'tokenable_id' => $userId,
            'name' => 'comment-questions-rpc-cest',
            'token' => hash('sha256', $token),
            'abilities' => json_encode(['*']),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    /**
     * Add a comment to a to-do and return its id.
     *
     * @param  array<string, mixed>  $values
     */
    private function comment(AcceptanceTester $I, string $token, int $ticketId, array $values): int
    {
        $added = $this->rpc($I, $token, 'addComment', ['values' => $values, 'module' => 'ticket', 'entityId' => $ticketId]);
        Assert::assertIsInt($added['result'] ?? null, 'the comment must be added: '.json_encode($added));

        return $added['result'];
    }

    /**
     * Call a Comments service method with a person's token.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> The decoded response.
     */
    private function rpc(AcceptanceTester $I, string $token, string $method, array $params): array
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer '.$token);
        $I->sendPost('/api/jsonrpc', json_encode([
            'jsonrpc' => '2.0',
            'method' => 'leantime.rpc.Comments.Comments.'.$method,
            'params' => $params,
            'id' => 1,
        ], JSON_THROW_ON_ERROR));
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();

        return json_decode($I->grabResponse(), true) ?? [];
    }
}
