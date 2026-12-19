<?php

namespace Unit\app\Domain\Auth\Controllers;

use Leantime\Domain\Auth\Controllers\UserInvite;
use Unit\TestCase;

/**
 * The sign-up has five screens: the account, then one set-up question per screen (light or
 * dark, how much on screen, text, background). Step numbers from older flows (in links and
 * half-finished sign-ups) must still land on a real screen.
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
            'light or dark' => [2, 2],
            'how much on screen' => [3, 3],
            'text' => [4, 4],
            'background, also the old finish screen' => [5, 5],
            'past the end goes to the last screen' => [9, 5],
        ];
    }

    public function test_each_set_up_screen_saves_one_setting(): void
    {
        $this->assertSame(
            [2 => 'colorMode', 3 => 'theme', 4 => 'themeFont', 5 => 'colorScheme'],
            array_map(fn ($s) => $s['choice'], UserInvite::SETUP_STEPS)
        );
        $this->assertSame(UserInvite::STEP_LAST, max(array_keys(UserInvite::SETUP_STEPS)));
    }

    public function test_the_sign_up_offers_a_few_backgrounds_with_company_colours_first(): void
    {
        $available = [
            'themeDefault' => ['name' => 'Leantime'],
            'copper' => ['name' => 'Copper'],
            'morning' => ['name' => 'Morning'],
            'ocean' => ['name' => 'Ocean'],
            'companyColors' => ['name' => 'Company colours'],
        ];

        $this->assertSame(['companyColors', 'themeDefault', 'ocean', 'morning'], array_keys(UserInvite::setupBackgrounds($available)));

        unset($available['companyColors']);
        $this->assertSame(['themeDefault', 'ocean', 'morning'], array_keys(UserInvite::setupBackgrounds($available)));
    }
}
