<?php

namespace Unit\app\Domain\Auth\Controllers;

use Leantime\Domain\Auth\Controllers\UserInvite;
use Unit\TestCase;

/**
 * The sign-up has three screens: account, "Make it yours" and finish. Step numbers from the
 * old five-step flow (in links and half-finished sign-ups) must still land on a real screen.
 */
class UserInviteStepsTest extends TestCase
{
    /**
     * @dataProvider stepProvider
     */
    public function test_every_step_number_lands_on_a_screen(int $requested, int $expected): void
    {
        $this->assertSame($expected, UserInvite::currentStep($requested));
    }

    public static function stepProvider(): array
    {
        return [
            'account' => [1, 1],
            'zero or less goes to account' => [0, 1],
            'old theme step goes to make it yours' => [2, UserInvite::STEP_PERSONALIZE],
            'make it yours' => [3, UserInvite::STEP_PERSONALIZE],
            'old routine step goes to finish' => [4, UserInvite::STEP_FINISH],
            'finish' => [5, UserInvite::STEP_FINISH],
            'past the end goes to finish' => [9, UserInvite::STEP_FINISH],
        ];
    }

    public function test_the_shortened_flow_skips_the_old_steps(): void
    {
        $this->assertSame(3, UserInvite::STEP_PERSONALIZE);
        $this->assertSame(5, UserInvite::STEP_FINISH);
    }
}
