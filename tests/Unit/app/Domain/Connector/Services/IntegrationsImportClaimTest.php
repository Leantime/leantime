<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Domain\Connector\Repositories\Integrations as IntegrationsRepo;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;
use Leantime\Domain\Connector\Services\Integrations;
use Unit\TestCase;

/**
 * The reviewed import payload can be claimed by one request only.
 */
class IntegrationsImportClaimTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function service(): Integrations
    {
        return new Integrations($this->make(IntegrationsRepo::class), $this->make(LeantimeEntities::class));
    }

    /**
     * A review token as the review step makes it: unique, with its deadline after the last dot.
     */
    private function token(string $prefix, int $secondsLeft = 3600): string
    {
        return $prefix.'-'.uniqid().'.'.(now()->getTimestamp() + $secondsLeft);
    }

    /**
     * Puts a reviewed payload in the session, as the review step does.
     */
    private function storeReviewedRows(string $token): void
    {
        session([
            'serValues' => serialize([['Title' => 'One']]),
            'serFields' => serialize([['sourceField' => 'Title', 'leantimeField' => 'headline']]),
            'serImportEntity' => 'tickets',
            'serImportToken' => $token,
        ]);
    }

    public function test_the_first_claim_gets_the_rows_and_a_later_one_gets_nothing(): void
    {
        $token = $this->token('claim-test');
        $this->storeReviewedRows($token);

        $first = $this->service()->claimCachedImportPayload($token);
        $this->assertSame([['Title' => 'One']], $first['values']);
        $this->assertSame('tickets', $first['entity'], 'the import uses the entity that was reviewed');
        $this->assertSame($token, session('serImportToken'), 'the claim leaves the session alone: a review another tab stored meanwhile must survive');

        // A reload, a second Confirm or a parallel request sends the same token. It was claimed,
        // so it gets nothing.
        $second = $this->service()->claimCachedImportPayload($token);
        $this->assertSame([], $second['values']);
    }

    public function test_confirming_one_tab_keeps_the_review_another_tab_stored_meanwhile(): void
    {
        $first = $this->token('tab-a');
        $this->storeReviewedRows($first);
        // Tab B checks another file while tab A's Confirm is on its way.
        $second = $this->token('tab-b');
        $this->storeReviewedRows($second);

        $this->assertSame([], $this->service()->claimCachedImportPayload($first)['values'], "tab A's older review imports nothing");
        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($second)['values'], "tab B's review can still be confirmed");
    }

    public function test_rows_without_a_token_are_not_imported(): void
    {
        session(['serValues' => serialize([['Title' => 'One']]), 'serFields' => serialize([['sourceField' => 'Title', 'leantimeField' => 'headline']])]);
        session()->forget('serImportToken');

        $this->assertSame([], $this->service()->claimCachedImportPayload('')['values']);
    }

    public function test_a_confirm_from_an_older_review_imports_nothing(): void
    {
        // Tab A reviewed with token "a"; tab B has reviewed another file since.
        $this->storeReviewedRows($this->token('claim-test-b'));

        $this->assertSame([], $this->service()->claimCachedImportPayload($this->token('claim-test-a'))['values']);
        $this->assertNotNull(session('serValues'), 'tab B can still confirm its own review');
    }

    public function test_a_review_past_its_deadline_imports_nothing(): void
    {
        $expired = $this->token('expired', -60);
        $this->storeReviewedRows($expired);
        $this->assertSame([], $this->service()->claimCachedImportPayload($expired)['values'], 'an old Confirm can\'t import once its claim record could be gone');

        $undated = 'no-deadline-'.uniqid();
        $this->storeReviewedRows($undated);
        $this->assertSame([], $this->service()->claimCachedImportPayload($undated)['values'], 'a token without a deadline is refused');
    }

    public function test_a_confirm_resent_after_the_cache_was_cleared_imports_nothing(): void
    {
        $token = $this->token('cache-cleared');
        $this->storeReviewedRows($token);
        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($token)['values']);

        // An admin clears all caches, which deletes the claim record, before the review's deadline.
        \Illuminate\Support\Facades\Cache::forget('connector.importClaimed.'.$token);

        $this->assertSame([], $this->service()->claimCachedImportPayload($token)['values'], 'the session remembers the claim');

        $next = $this->token('next-review');
        $this->storeReviewedRows($next);
        $this->assertSame([['Title' => 'One']], $this->service()->claimCachedImportPayload($next)['values'], 'the next review can still be confirmed');
    }
}
