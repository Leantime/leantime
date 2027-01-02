<?php

namespace Unit\app\Domain\Notifications\Models;

use Leantime\Domain\Notifications\Models\EmailFrequency;
use Unit\TestCase;

final class EmailFrequencyTest extends TestCase
{
    /** The label says "6 hours", so the number has to be 6 hours in seconds; and so on. */
    public function test_every_choice_is_the_number_its_label_says(): void
    {
        $lengths = [
            'label.1min' => 60, 'label.5min' => 5 * 60, 'label.15min' => 15 * 60, 'label.30min' => 30 * 60,
            'label.1h' => 3600, 'label.3h' => 3 * 3600, 'label.6h' => 6 * 3600, 'label.12h' => 12 * 3600,
            'label.24h' => 86400, 'label.48h' => 2 * 86400, 'label.1w' => 7 * 86400,
        ];

        $this->assertSame($lengths, array_flip(EmailFrequency::CHOICES));
    }

    public function test_the_old_number_for_six_hours_reads_as_six_hours(): void
    {
        $this->assertSame(21600, EmailFrequency::seconds('36000'));
        $this->assertSame(43200, EmailFrequency::seconds('43200'));
    }

    public function test_nothing_chosen_reads_as_zero(): void
    {
        foreach ([false, null, '', '0', 'soon', -5, []] as $stored) {
            $this->assertSame(0, EmailFrequency::seconds($stored));
        }
    }

    public function test_choices_start_at_the_shortest_wait(): void
    {
        $this->assertSame([86400, 172800, 604800], array_keys(EmailFrequency::choicesFrom(86400)));
        $this->assertSame([86400, 172800, 604800], array_keys(EmailFrequency::choicesFrom(50000)));
        $this->assertCount(count(EmailFrequency::CHOICES), EmailFrequency::choicesFrom(0));
    }

    public function test_a_wait_no_page_offers_still_has_words(): void
    {
        $this->assertStringContainsString('2', EmailFrequency::label(7200));
    }
}
