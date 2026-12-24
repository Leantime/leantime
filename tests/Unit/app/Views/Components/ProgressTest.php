<?php

namespace Unit\app\Views\Components;

use Illuminate\Support\Facades\Blade;
use Unit\TestCase;

/**
 * feedback.progress: htmx only animates a bar whose id is the same before and after a swap.
 */
class ProgressTest extends TestCase
{
    public function test_the_bar_gets_its_own_id_from_the_track(): void
    {
        $html = Blade::render('<x-global::feedback.progress id="setup" :value="25" />');

        $this->assertMatchesRegularExpression('/<div[^>]*\blt-progress\b[^>]*id="setup"|<div[^>]*id="setup"[^>]*\blt-progress\b/', $html);
        $this->assertMatchesRegularExpression('/<div class="progress-bar[^>]*id="setup-bar"[^>]*width: 25%/s', $html);
    }

    public function test_without_an_id_nothing_gets_one(): void
    {
        $this->assertStringNotContainsString('id="', Blade::render('<x-global::feedback.progress :value="25" />'));
    }
}
