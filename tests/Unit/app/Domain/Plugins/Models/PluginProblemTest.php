<?php

namespace Unit\app\Domain\Plugins\Models;

use Leantime\Domain\Plugins\Models\PluginProblem;
use Unit\TestCase;

/**
 * Why a plugin can't be turned on, in words for an administrator. The marketplace's own text is
 * shown when it was written to be read, always as plain text, and only with a link to the docs.
 */
final class PluginProblemTest extends TestCase
{
    public function test_too_many_users_gives_both_numbers_and_what_to_do(): void
    {
        $problem = PluginProblem::fromMarketplace(['valid' => false, 'error' => 'invalid_user_count', 'user_limit' => 3], 10);

        $this->assertStringContainsString('up to 3 active users', $problem->message);
        $this->assertStringContainsString('your Leantime has 10', $problem->message);
        $this->assertStringContainsString('Your data is kept', $problem->message);
        $this->assertSame('plugin-wont-enable', $problem->help);
    }

    public function test_the_messages_send_people_to_the_tabs_by_name(): void
    {
        foreach (['invalid_user_count', 'bundle_plan_inactive', 'some_new_code'] as $error) {
            $this->assertStringContainsString('turn the plugin on again under Manage', PluginProblem::fromMarketplace(['valid' => false, 'error' => $error], 10)->message);
        }

        foreach (['Missing required parameters', 'invalid_license', 'plugin_not_in_bundle'] as $error) {
            $this->assertStringContainsString('choose Change key', PluginProblem::fromMarketplace(['valid' => false, 'error' => $error], 10)->message);
        }
    }

    public function test_a_key_someone_just_typed_gets_words_without_a_saved_key(): void
    {
        foreach ([
            ['error' => 'We could not find this license key.', 'reason' => 'license_key_not_found'],
            ['error' => 'invalid_license'],
            ['error' => 'plugin_not_in_bundle'],
            ['error' => 'x', 'reason' => 'no_activations_left'],
        ] as $answer) {
            $message = PluginProblem::fromTypedKey($answer, 10)->message;

            $this->assertStringNotContainsString('saved', $message);
            $this->assertStringNotContainsString('text.plugin', $message);
        }

        // A refusal we have no words for keeps the marketplace's own.
        $this->assertSame('Wait & see', PluginProblem::fromTypedKey(['error' => '<p>Wait &amp; see</p>', 'reason' => 'activation_failed'], 10)->message);
    }

    public function test_without_the_limit_it_still_gives_the_number_it_knows(): void
    {
        $problem = PluginProblem::fromMarketplace(['valid' => false, 'error' => 'invalid_user_count'], 10);

        $this->assertStringContainsString('Your Leantime has 10 active users', $problem->message);
    }

    public function test_an_answer_written_to_be_read_is_shown_as_plain_text(): void
    {
        $problem = PluginProblem::fromMarketplace([
            'valid' => false,
            'reason' => 'license_key_not_found',
            'error' => 'Your key &amp; <b>plugin</b><script>alert(1)</script>',
            'help_url' => 'https://docs.leantime.io/installation/plugin-licenses/#somewhere',
        ], 1);

        $this->assertSame('Your key & pluginalert(1)', $problem->message);
        $this->assertSame('https://docs.leantime.io/installation/plugin-licenses/#somewhere', $problem->helpUrl);
    }

    public function test_internal_texts_and_codes_are_never_shown(): void
    {
        foreach (['invalid_license', 'Remaining activations is equal to zero', 'Could not activate key', 'some_new_code', ''] as $error) {
            $message = PluginProblem::fromMarketplace(['valid' => false, 'error' => $error], 1)->message;

            $this->assertNotSame('', $message);
            $this->assertStringNotContainsString('text.plugin_problem', $message, $error);
            if ($error !== '') {
                $this->assertStringNotContainsString($error, $message);
            }
        }
    }

    public function test_only_links_to_the_docs_are_used(): void
    {
        foreach (['https://docs.leantime.io.example.com/x', 'http://docs.leantime.io/x', 'javascript:alert(1)', '//example.com', ['x']] as $url) {
            $problem = PluginProblem::fromMarketplace(['valid' => false, 'error' => 'invalid_license', 'help_url' => $url], 1);

            $this->assertNull($problem->helpUrl);
        }
    }

    public function test_missing_files_have_their_own_help_page(): void
    {
        $this->assertSame('plugin-files-missing', PluginProblem::of('files_missing')->help);
        $this->assertSame('plugin-wont-enable', PluginProblem::of('needs_newer_leantime', '3.17', '3.16')->help);
        $this->assertSame('plugin-wont-enable', PluginProblem::of('needs_newer_plugin', '3.18')->help);
        $this->assertSame('plugin-wont-enable', PluginProblem::fromMarketplace(['valid' => false, 'error' => 'invalid_license'], 1)->help);
    }
}
