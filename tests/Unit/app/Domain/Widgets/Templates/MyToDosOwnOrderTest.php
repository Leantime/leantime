<?php

namespace Unit\app\Domain\Widgets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Unit\TestCase;

/**
 * The menu entry that clears a dragged order is hidden until there is one. It is always in the page,
 * because the first drag shows it without drawing the widget again (nestedSortable.js).
 */
final class MyToDosOwnOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        app()->instance(Gate::class, $this->createStub(Gate::class));
        session(['userdata.id' => 2]);
    }

    /** @return array{0: int, 1: int} How many parts of the entry are in the page, and how many are hidden. */
    private function entry(bool $hasOwnOrder): array
    {
        $html = view('widgets::partials.myToDos', [
            'tpl' => new class
            {
                public function __call(string $name, array $arguments): string
                {
                    return '';
                }
            },
            'hasOwnOrder' => $hasOwnOrder,
            'groupBy' => 'time',
        ])->render();

        return [
            preg_match_all('/<li[^>]* data-own-order/', $html),
            preg_match_all('/<li[^>]* data-own-order\s+hidden/', $html),
        ];
    }

    public function test_the_entry_shows_only_with_an_own_order(): void
    {
        $this->assertSame([2, 2], $this->entry(false));
        $this->assertSame([2, 0], $this->entry(true));
    }
}
