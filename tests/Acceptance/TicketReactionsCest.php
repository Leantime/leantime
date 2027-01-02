<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

class TicketReactionsCest
{
    private int $ticketId = 0;

    private int $parentCommentId = 0;

    private int $replyCommentId = 0;

    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');

        $projectId = (int) $I->grabFromDatabase('zp_projects', 'id', []);
        $userId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $reactorId = (int) $I->haveInDatabase('zp_user', [
            'username' => 'reaction-viewer@example.test',
            'password' => '',
            'firstname' => 'Synthetic',
            'lastname' => 'Reactor',
            'phone' => '',
            'role' => '50',
        ]);

        $this->ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'Direct link reaction test',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $userId,
            'editorId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);

        $this->parentCommentId = (int) $I->haveInDatabase('zp_comment', [
            'module' => 'ticket',
            'userId' => $userId,
            'commentParent' => 0,
            'date' => '2026-10-01 10:00:00',
            'moduleId' => $this->ticketId,
            'text' => '<p>Synthetic parent comment</p>',
        ]);
        $this->replyCommentId = (int) $I->haveInDatabase('zp_comment', [
            'module' => 'ticket',
            'userId' => $reactorId,
            'commentParent' => $this->parentCommentId,
            'date' => '2026-10-01 10:05:00',
            'moduleId' => $this->ticketId,
            'text' => '<p>Synthetic reply</p>',
        ]);

        foreach ([$this->parentCommentId, $this->replyCommentId] as $commentId) {
            $I->haveInDatabase('zp_reactions', [
                'userId' => $reactorId,
                'moduleId' => $commentId,
                'module' => 'comment',
                'reaction' => 'like',
                'date' => '2026-10-01 10:10:00',
            ]);
        }

        $I->amOnPage('/projects/changeCurrentProject/'.$projectId);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function directTicketLinkInitializesCommentReactionsOnce(AcceptanceTester $I): void
    {
        $I->wantTo('Open a to-do through its direct link and see each reaction widget load once');

        $I->amOnPage('/tickets/showTicket/'.$this->ticketId);
        $I->waitForElementVisible('.nyroModalCont', 60);
        $this->assertReactionsLoaded($I);
        $this->assertReactionGetCounts($I, 1);

        // The loaded widget is interactive: adding a reaction posts only the toggle request,
        // without another load of either reaction widget.
        $I->clickWithRetry('#reactions-'.$this->parentCommentId.' .add-reaction-btn');
        $I->waitForElementVisible('.reaction-emoji-picker__btn', 15);
        $I->click('.reaction-emoji-picker__btn:nth-child(2)');
        $I->waitForElementVisible('#reactions-'.$this->parentCommentId.' .reaction-list .reaction-btn:nth-child(2)', 30);
        Assert::assertSame(2, (int) $I->executeJS(
            'return document.querySelectorAll("#reactions-'.$this->parentCommentId.' .reaction-btn").length;'
        ));
        $this->assertReactionGetCounts($I, 1);

        $this->closeTicketModal($I);
        $this->openTicketFromCard($I);
        $this->assertReactionGetCounts($I, 2);

        $this->closeTicketModal($I);
        $this->openTicketFromCard($I);
        $this->assertReactionGetCounts($I, 3);
    }

    private function assertReactionsLoaded(AcceptanceTester $I): void
    {
        foreach ([$this->parentCommentId, $this->replyCommentId] as $commentId) {
            $I->waitForElementVisible('#reactions-'.$commentId.' .add-reaction-btn', 60);
            $I->waitForElementVisible('#reactions-'.$commentId.' .reaction-btn', 60);
            Assert::assertSame('1', trim($I->grabTextFrom('#reactions-'.$commentId.' .reaction-count')));
        }
    }

    private function assertReactionGetCounts(AcceptanceTester $I, int $expected): void
    {
        $counts = $I->executeJS(<<<'JS'
            return performance.getEntriesByType('resource').reduce(function (counts, entry) {
                if (!entry.name.includes('/hx/comments/reactions/get?commentId=')) {
                    return counts;
                }
                var commentId = new URL(entry.name).searchParams.get('commentId');
                counts[commentId] = (counts[commentId] || 0) + 1;
                return counts;
            }, {});
        JS);

        foreach ([$this->parentCommentId, $this->replyCommentId] as $commentId) {
            Assert::assertSame(
                $expected,
                (int) ($counts[(string) $commentId] ?? 0),
                'Unexpected reaction-widget GET count for comment '.$commentId.': '.json_encode($counts)
            );
        }
    }

    private function closeTicketModal(AcceptanceTester $I): void
    {
        $I->executeJS('jQuery.nmTop() && jQuery.nmTop().close();');
        $I->waitForElementNotVisible('.nyroModalCont', 30);
        $I->wait(1);
    }

    private function openTicketFromCard(AcceptanceTester $I): void
    {
        $I->waitForElementVisible('#ticket_'.$this->ticketId.' h4 a', 30);
        $I->clickWithRetry('#ticket_'.$this->ticketId.' h4 a');
        $I->waitForElementVisible('.nyroModalCont', 60);
        $this->assertReactionsLoaded($I);
    }
}
