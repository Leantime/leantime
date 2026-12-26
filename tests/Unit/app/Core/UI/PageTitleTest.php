<?php

namespace Unit\app\Core\UI;

use Illuminate\Support\HtmlString;
use Leantime\Core\UI\PageTitle;
use Unit\TestCase;

/**
 * The browser tab title reads "<page name> · <project name> · <site name>". The page name comes
 * from the first page header on the page; the project only shows on project pages.
 */
final class PageTitleTest extends TestCase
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

    public function test_decodes_project_and_site_names_once_and_keeps_angle_brackets(): void
    {
        $this->assertSame('Files · R&D · Cafe <PM>', PageTitle::build('Files', 'R&amp;D', 'Cafe <PM>'));
        $this->assertSame('Files · A&amp;B · Leantime', PageTitle::build('Files', 'A&amp;amp;B', ''));
    }

    public function test_a_heading_is_turned_into_plain_text_once(): void
    {
        $title = new PageTitle;
        $title->claim("<span class='fa fa-gauge-high'></span>\n   Project: Cafe &lt;PM&gt; ");

        $this->assertSame('Project: Cafe <PM>', $title->name());
        $this->assertSame('Project: Cafe <PM> · Leantime', PageTitle::build($title->name(), '', 'Leantime'));
    }

    public function test_the_first_header_keeps_the_name(): void
    {
        $title = new PageTitle;

        $title->claim('   ');
        $this->assertSame('', $title->name(), 'An empty heading does not name the page.');

        $title->claim('To-Dos');
        $title->claim('Edit Milestone');
        $title->offer('Sprint 4');
        $this->assertSame('To-Dos', $title->name());
    }

    public function test_the_switcher_names_the_page_unless_its_header_has_a_title(): void
    {
        $fromSwitcher = new PageTitle;
        $fromSwitcher->offer('To-Dos');
        $fromSwitcher->claim('');
        $this->assertSame('To-Dos', $fromSwitcher->name());

        $explicit = new PageTitle;
        $explicit->offer('To-Dos');
        $explicit->claim('', 'Sprint board');
        $this->assertSame('Sprint board', $explicit->name());

        $later = new PageTitle;
        $later->offer('Docs');
        $later->claim('');
        $later->claim('', 'Edit article');
        $this->assertSame('Docs', $later->name(), 'A later header does not replace the first one.');
    }

    public function test_switcher_names_keep_plain_text_and_strip_markup_only_from_html(): void
    {
        $plain = new PageTitle;
        $plain->offer('Sprint <4>');
        $this->assertSame('Sprint <4>', $plain->name());

        $html = new PageTitle;
        $html->offer(new HtmlString('<strong>Goals</strong>'));
        $this->assertSame('Goals', $html->name());
    }

    public function test_set_replaces_the_name(): void
    {
        $title = new PageTitle;
        $title->claim('To-Dos');
        $title->set('Board');
        $this->assertSame('Board', $title->name());
    }
}
