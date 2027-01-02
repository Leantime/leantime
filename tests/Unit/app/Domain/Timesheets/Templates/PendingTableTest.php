<?php

namespace Unit\app\Domain\Timesheets\Templates;

use Unit\TestCase;

/** The timesheet tables are built by a script; until then they keep their place without showing. */
final class PendingTableTest extends TestCase
{
    public function test_both_timesheet_tables_wait_for_the_script(): void
    {
        foreach (['showAll', 'showMyList'] as $page) {
            $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Timesheets/Templates/'.$page.'.blade.php');

            $this->assertMatchesRegularExpression('/<table[^>]*class="[^"]*\blt-table-pending\b[^"]*"[^>]*id="allTimesheetsTable"/', $template, $page);
        }
    }

    public function test_everything_that_waits_shows_by_itself_when_the_script_fails(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/tables.css');

        foreach (['.lt-table-pending:not(.dataTable) ~ *', '.lt-tabs-actions:has(.tableButtons:empty)'] as $selector) {
            $found = preg_match('/'.preg_quote($selector, '/').'[^{}]*\{([^}]*)\}/', $css, $rule);

            $this->assertSame(1, $found, $selector);
            $this->assertStringContainsString('visibility: hidden', $rule[1]);
            $this->assertStringContainsString('animation: lt-table-show 0s 3s forwards', $rule[1]);
        }
    }

    /** The columns left out while waiting are the to-do table's; in a timesheet they are other columns. */
    public function test_only_the_to_do_table_leaves_columns_out_while_it_waits(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/tables.css');

        $this->assertSame(1, preg_match_all('/^(\S*)\.lt-table-pending[^{]*nth-child/m', $css, $rules));
        $this->assertSame(['.ticketTable'], $rules[1]);
    }
}
