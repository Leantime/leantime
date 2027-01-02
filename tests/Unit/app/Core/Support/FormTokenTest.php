<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Support\FormToken;
use Unit\TestCase;

/**
 * The hidden code of the account, user, API key and two-factor forms: it stays the same while the
 * session lives, and only the session's own code is accepted.
 */
final class FormTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        session()->forget(['formTokenName', 'formTokenValue']);
    }

    /**
     * The hidden field as a page loaded right now would carry it.
     *
     * @return array<string, string>
     */
    private function loadForm(): array
    {
        FormToken::ensure();

        return [session('formTokenName') => session('formTokenValue')];
    }

    public function test_a_form_still_works_after_other_pages_were_loaded(): void
    {
        $firstTab = $this->loadForm();
        $secondTab = $this->loadForm();

        $this->assertTrue(FormToken::matches($firstTab));
        $this->assertTrue(FormToken::matches($secondTab));
    }

    public function test_two_first_pages_loading_at_once_carry_the_same_code(): void
    {
        session()->regenerateToken();
        $firstPage = $this->loadForm();

        // The second page read the session before the first one saved its code.
        session()->forget(['formTokenName', 'formTokenValue']);
        $secondPage = $this->loadForm();

        $this->assertSame($firstPage, $secondPage);
        $this->assertTrue(FormToken::matches($firstPage));
    }

    public function test_another_session_gets_another_code(): void
    {
        session()->regenerateToken();
        $mine = $this->loadForm();

        session()->forget(['formTokenName', 'formTokenValue']);
        session()->regenerateToken();
        $this->loadForm();

        $this->assertFalse(FormToken::matches($mine));
    }

    public function test_the_code_is_long_and_random(): void
    {
        FormToken::ensure();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', session('formTokenName'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', session('formTokenValue'));
        $this->assertNotSame(session('formTokenName'), session('formTokenValue'));
    }

    public function test_a_renewed_code_refuses_the_old_form(): void
    {
        $before = $this->loadForm();

        FormToken::renew();

        $this->assertFalse(FormToken::matches($before));
        $this->assertTrue(FormToken::matches($this->loadForm()));
    }

    /**
     * @dataProvider refusedForms
     *
     * @param  array<array-key, mixed>  $submitted
     */
    public function test_a_wrong_or_missing_code_is_refused(array $submitted): void
    {
        session(['formTokenName' => 'formToken', 'formTokenValue' => 'expected-token']);

        $this->assertFalse(FormToken::matches($submitted));
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function refusedForms(): array
    {
        return [
            'no code' => [['phone' => '555']],
            'wrong value' => [['formToken' => 'something-else']],
            'empty value' => [['formToken' => '']],
            'right value under another name' => [['other' => 'expected-token']],
            'a list instead of text' => [['formToken' => ['expected-token']]],
            'the boolean true' => [['formToken' => true]],
        ];
    }

    public function test_a_session_without_a_code_accepts_nothing(): void
    {
        $this->assertFalse(FormToken::matches([]));
        $this->assertFalse(FormToken::matches(['' => '']));
        $this->assertFalse(FormToken::matches(['formToken' => 'expected-token']));
    }
}
