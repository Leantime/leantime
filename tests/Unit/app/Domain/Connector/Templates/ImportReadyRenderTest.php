<?php

namespace Unit\app\Domain\Connector\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The import's Ready screen says what an import does to to-dos already in Leantime.
 */
final class ImportReadyRenderTest extends TestCase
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
     * The Ready screen for a review with this structure.
     *
     * @param  array<string, mixed>  $structure
     */
    private function ready(array $structure): string
    {
        $provider = new class
        {
            public function stepUrl(string $step, ?int $integrationId): string
            {
                return '/connector/integration?step='.$step;
            }
        };

        return view('connector::partials.checkReady', [
            'structure' => $structure, 'provider' => $provider, 'integrationId' => null, 'readyTitle' => 'Ready',
            'importLabel' => 'Import', 'kindIcons' => [], 'fixes' => [], 'matchParams' => [], 'fixChoices' => [],
        ])->render();
    }

    public function test_it_says_when_the_import_clears_parents_and_only_then(): void
    {
        $notice = e(__('text.import_ready_clears_parents'));

        $this->assertStringContainsString($notice, $this->ready(['clearsParents' => true]));
        $this->assertStringNotContainsString($notice, $this->ready(['clearsParents' => false]));
    }

    public function test_it_names_the_milestones_that_arent_linked(): void
    {
        $html = $this->ready(['unlinkedMilestones' => [
            ['name' => 'Go <live>', 'project' => 'Shop', 'rows' => 1],
            ['name' => 'Next year', 'project' => 'Website', 'rows' => 1200],
        ]]);

        $this->assertStringContainsString(e(sprintf(__('label.import_ready_milestones_unlinked'), '2')), $html);
        $this->assertStringContainsString(e('Go <live>'), $html);
        $this->assertStringContainsString('Website · 1,200 to-dos', $html);
        $this->assertStringContainsString(e(__('text.import_ready_milestones_unlinked')), $html);
        $this->assertStringNotContainsString(e(__('text.import_ready_milestones_unlinked')), $this->ready([]));
    }
}
