<?php

namespace Unit\app\Core\UI;

use Leantime\Core\UI\PageTitle;
use Unit\TestCase;

/**
 * The browser tab title reads "<page name> · <project name> · <site name>". The page name comes
 * from the first page header on the page; the project only shows on project pages.
 */
class PageTitleTest extends TestCase
{
    public function test_builds_page_project_and_site_name(): void
    {
        $this->assertSame(
            'To-Dos · Spring menu launch · Leantime',
            PageTitle::build('To-Dos', 'Spring menu launch', 'Leantime')
        );
    }

    public function test_leaves_out_an_empty_project(): void
    {
        $this->assertSame('My Work · Leantime', PageTitle::build('My Work', '', 'Leantime'));
        $this->assertSame('My Work · Leantime', PageTitle::build('My Work', null, 'Leantime'));
    }

    public function test_uses_the_company_site_name(): void
    {
        $this->assertSame('Files · Launch · Acme PM', PageTitle::build('Files', 'Launch', 'Acme PM'));
    }

    public function test_falls_back_to_leantime_without_a_site_name(): void
    {
        $this->assertSame('Files · Leantime', PageTitle::build('Files', '', ''));
        $this->assertSame('Leantime', PageTitle::build(null, null, null));
    }

    public function test_leaves_out_the_project_when_the_page_name_already_says_it(): void
    {
        $this->assertSame(
            'Project: Spring menu launch · Leantime',
            PageTitle::build('Project: Spring menu launch', 'Spring menu launch', 'Leantime')
        );
    }

    public function test_turns_heading_markup_into_plain_text(): void
    {
        $this->assertSame(
            'Project Dashboard · R&D · Leantime',
            PageTitle::build("<span class='fa fa-gauge-high'></span>\n   Project   Dashboard ", 'R&amp;D', 'Leantime')
        );
    }

    public function test_keeps_angle_brackets_in_project_and_site_names(): void
    {
        $this->assertSame('Files · A<B · Cafe <PM>', PageTitle::build('Files', 'A<B', 'Cafe <PM>'));
    }

    public function test_the_first_offered_name_wins_and_set_replaces_it(): void
    {
        $title = new PageTitle;
        $this->assertSame('', $title->name());

        $title->offer('   ');
        $this->assertSame('', $title->name(), 'An empty heading does not claim the title.');

        $title->offer('To-Dos');
        $title->offer('Edit Milestone');
        $this->assertSame('To-Dos', $title->name());

        $title->set('Board');
        $this->assertSame('Board', $title->name());
    }
}
