<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

/**
 * The period picker's variants: the reports' dropdown, a stepper (‹ Dec 7 – 13 ›) whose missing
 * links are limits, and a calendar whose window comes from min / max.
 */
final class PeriodPickerTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-periodpicker-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');
        $compiler->anonymousComponentNamespace('tickets::components', 'tickets');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');
        $finder->addNamespace('tickets', APP_ROOT.'/app/Domain/Tickets/Templates');

        $factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return (string) $factory->file($file, $data)->render();
    }

    public function test_the_stepper_shows_the_range_and_links_both_ways(): void
    {
        $html = $this->render('<x-global::periodpicker variant="stepper" from="2026-12-07" to="2026-12-13" prevUrl="/w?week=-1" nextUrl="/w?week=1" />');

        $this->assertStringContainsString('lt-periodpicker--stepper', $html);
        $this->assertStringContainsString('Dec 7 – 13', $html);
        $this->assertStringContainsString('href="/w?week=-1"', $html);
        $this->assertStringContainsString('href="/w?week=1"', $html);
        $this->assertStringNotContainsString('is-disabled', $html);
        $this->assertStringNotContainsString('lt-periodpicker-cal', $html, 'no calendar without a calendarUrl');
    }

    public function test_a_missing_link_is_a_limit_and_disables_that_arrow(): void
    {
        $html = $this->render('<x-global::periodpicker variant="stepper" from="2026-12-07" to="2026-12-13" nextUrl="/w?week=1" />');

        $this->assertSame(1, substr_count($html, 'is-disabled'));
        $this->assertMatchesRegularExpression('/<span class="lt-periodpicker-step is-disabled" aria-disabled="true" role="link"[^>]*>\s*<i class="fa fa-chevron-left"/', $html, 'a disabled link, announced as one');
        $this->assertStringContainsString('href="/w?week=1"', $html);
    }

    public function test_ranges_across_months_and_years_name_both_ends(): void
    {
        $this->assertStringContainsString('Nov 30 – Dec 6', $this->render('<x-global::periodpicker variant="stepper" from="2026-11-30" to="2026-12-06" />'));
        $this->assertStringContainsString('Dec 28, 2026 – Jan 3, 2027', $this->render('<x-global::periodpicker variant="stepper" from="2026-12-28" to="2027-01-03" />'));
    }

    public function test_a_stepper_with_a_calendar_url_opens_a_calendar_limited_by_min_and_max(): void
    {
        $html = $this->render('<x-global::periodpicker variant="stepper" from="2026-12-07" to="2026-12-13" calendarUrl="/w?date={date}" min="2026-12-07" max="2026-12-20" />');

        $this->assertStringContainsString('lt-periodpicker-btn--bare', $html);
        $this->assertStringContainsString('data-url="/w?date={date}"', $html);
        $this->assertStringContainsString('data-min="2026-12-07"', $html);
        $this->assertStringContainsString('data-max="2026-12-20"', $html);
        $this->assertStringContainsString('data-selected="2026-12-07"', $html);
    }

    public function test_the_calendar_variant_is_a_pill_with_the_range(): void
    {
        $html = $this->render('<x-global::periodpicker variant="calendar" from="2026-12-07" to="2026-12-13" calendarUrl="/w?date={date}" />');

        $this->assertStringContainsString('lt-periodpicker--calendar', $html);
        $this->assertMatchesRegularExpression('/<button type="button" class="lt-periodpicker-btn"[^>]*>\s*<i class="fa fa-calendar"/', $html);
        $this->assertStringContainsString('<span class="lt-periodpicker-range">Dec 7 – 13</span>', $html);
        $this->assertStringContainsString('lt-periodpicker-cal', $html);
        $this->assertStringNotContainsString('lt-periodpicker-step', $html);
    }

    public function test_month_names_follow_the_users_language(): void
    {
        // The user's language comes from the date helper (their language setting).
        $helper = $this->createMock(\Leantime\Core\Support\DateTimeHelper::class);
        $helper->method('userNow')->willReturn(\Carbon\CarbonImmutable::now()->locale('de_DE'));
        app()->instance(\Leantime\Core\Support\DateTimeHelper::class, $helper);
        try {
            $html = $this->render('<x-global::periodpicker variant="stepper" from="2026-12-28" to="2027-01-03" />');
        } finally {
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }

        // Carbon's short German months may carry a dot ("Dez.") depending on its locale data.
        $this->assertMatchesRegularExpression('/Dez\.? 28, 2026 – Jan\.? 3, 2027/u', $html);
    }

    public function test_the_arrows_are_named_for_their_unit(): void
    {
        $html = $this->render('<x-global::periodpicker variant="stepper" unit="month" from="2026-12-01" to="2026-12-31" prevUrl="/m?m=-1" nextUrl="/m?m=1" />');

        // The text, or its key where the test app has no translations loaded.
        $this->assertMatchesRegularExpression('/aria-label="(Previous month|label\\.period_prev_month)"/', $html);
        $this->assertMatchesRegularExpression('/aria-label="(Next month|label\\.period_next_month)"/', $html);
    }

    public function test_the_stepper_and_calendar_need_their_dates_and_the_calendar_its_url(): void
    {
        foreach ([
            '<x-global::periodpicker variant="stepper" to="2026-12-13" />',
            '<x-global::periodpicker variant="stepper" from="2026-12-07" />',
            '<x-global::periodpicker variant="calendar" from="2026-12-07" to="2026-12-13" />',
        ] as $template) {
            try {
                $this->render($template);
                $this->fail('expected an error for '.$template);
            } catch (\Throwable $e) {
                $this->assertStringContainsString('periodpicker:', $e->getMessage().($e->getPrevious()?->getMessage() ?? ''), $template);
            }
        }
    }

    public function test_pickers_with_different_periods_get_different_ids_and_a_passed_id_wins(): void
    {
        $id = fn (string $html) => preg_match('/id="(ltPeriodPicker[0-9a-f]{8})"/', $html, $m) ? $m[1] : null;
        $week = $id($this->render('<x-global::periodpicker variant="stepper" from="2026-12-07" to="2026-12-13" />'));
        $longer = $id($this->render('<x-global::periodpicker variant="stepper" from="2026-12-07" to="2026-12-20" />'));

        $this->assertNotNull($week);
        $this->assertNotSame($week, $longer, 'same start, different end');

        $html = $this->render('<x-global::periodpicker variant="stepper" id="plannerWeek" from="2026-12-07" to="2026-12-13" />');
        $this->assertSame(1, substr_count($html, 'id="plannerWeek"'));
        $this->assertStringNotContainsString('id="ltPeriodPicker', $html);
    }
}
