<?php

namespace Unit\app\Views\Components;

use Unit\TestCase;

/**
 * A searchable select is a plain select until the script replaces it. When the two take different
 * room, everything below moves at that moment, and people click the wrong thing.
 */
final class SelectKeepsItsSizeTest extends TestCase
{
    public function test_a_searchable_select_stands_on_its_own_line_from_the_start(): void
    {
        $this->assertMatchesRegularExpression('/select:where\(\[data-lt-select\]\) \{[^}]*display: block;[^}]*margin-bottom: 5px;/', $this->css('forms'));
    }

    public function test_a_select_for_several_values_is_one_row_high_from_the_start(): void
    {
        $this->assertMatchesRegularExpression('/select\[multiple\]:where\(\[data-lt-select\]\) \{[^}]*height: var\(--ss-main-height/', $this->css('forms'));
    }

    public function test_my_timesheet_columns_have_their_final_width_from_the_start(): void
    {
        $this->assertMatchesRegularExpression('/\.timesheetTable select\[data-lt-select\] \{[^}]*width: var\(--field-width-sm\);/', $this->css('overwrites'));
    }

    private function css(string $file): string
    {
        return (string) file_get_contents(APP_ROOT.'/public/assets/css/components/'.$file.'.css');
    }
}
