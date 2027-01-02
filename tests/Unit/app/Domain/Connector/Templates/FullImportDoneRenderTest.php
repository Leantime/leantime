<?php

namespace Unit\app\Domain\Connector\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The last step of the full import only says that all is well when it is.
 */
final class FullImportDoneRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Rendering a view asks both, and unit tests have no database.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(PermissionService::class, $this->createMock(PermissionService::class));
    }

    /**
     * @param  array<string, mixed>|null  $counted
     * @param  array<int, string>  $notes
     */
    private function done(?array $counted, array $notes = []): string
    {
        return view('connector::partials.fullImportDone', ['done' => ['counted' => $counted, 'notes' => $notes]])->render();
    }

    public function test_it_says_when_something_is_missing(): void
    {
        $html = $this->done(['rows' => ['projects' => [2, 2], 'todos' => [1200, 1199]], 'passwords' => 3, 'invitations' => 0]);

        $this->assertStringContainsString(e(__('headlines.import_everything_short')), $html);
        $this->assertStringNotContainsString(e(__('headlines.import_everything_done')), $html);
        $this->assertStringContainsString('1,199', $html);
    }

    public function test_the_owner_who_isnt_in_the_file_is_no_difference(): void
    {
        $html = $this->done(['rows' => ['people' => [3, 4]], 'passwords' => 3, 'invitations' => 0]);

        $this->assertStringContainsString(e(__('headlines.import_everything_done')), $html);
        $this->assertStringContainsString(e(__('text.import_everything_plus_you')), $html);
        $this->assertStringContainsString(e(sprintf(__('label.import_everything_do_passwords'), 3)), $html);
        $this->assertStringNotContainsString(e(__('text.import_everything_do_invites')), $html);
    }

    public function test_without_a_count_it_claims_none(): void
    {
        $html = $this->done(null);

        $this->assertStringContainsString(e(__('headlines.import_everything_done')), $html);
        $this->assertStringNotContainsString(e(__('text.import_everything_proof')), $html);
    }

    public function test_names_from_the_file_are_no_html(): void
    {
        $html = $this->done(null, ['<img src=x onerror=alert(1)>.php']);

        $this->assertStringNotContainsString('<img src=x', $html);
    }
}
