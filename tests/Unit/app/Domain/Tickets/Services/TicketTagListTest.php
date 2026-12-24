<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Services\Tickets;
use ReflectionMethod;
use Unit\TestCase;

/**
 * New to-dos take tags as a comma-separated string or a list (assistants send both). Anything
 * else is a validation error, so bulkAddTasks reports that task instead of stopping the batch.
 */
final class TicketTagListTest extends TestCase
{
    private function tagList(mixed $tags): string
    {
        return (new ReflectionMethod(Tickets::class, 'tagList'))->invoke(null, $tags);
    }

    public function test_strings_and_lists_give_the_same_tags(): void
    {
        $this->assertSame('agent,review', $this->tagList(' agent, review ,'));
        $this->assertSame('agent,review', $this->tagList(['agent', ' review', '']));
        $this->assertSame('', $this->tagList(''));
        $this->assertSame('', $this->tagList(null));
    }

    public function test_other_values_are_refused(): void
    {
        foreach ([42, ['agent', 3], ['nested' => ['agent']]] as $tags) {
            try {
                $this->tagList($tags);
                $this->fail('Accepted tags '.json_encode($tags));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
