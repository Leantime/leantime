<?php

namespace Unit\app\Domain\Projects\Support;

use Leantime\Domain\Projects\Support\TypedBudget;
use PHPUnit\Framework\TestCase;

final class TypedBudgetTest extends TestCase
{
    /**
     * @dataProvider costs
     */
    public function test_a_budget_cost_is_read_whole(mixed $typed, ?int $expected): void
    {
        $this->assertSame($expected, TypedBudget::cost($typed));
    }

    /**
     * @return array<string, array{mixed, ?int}>
     */
    public static function costs(): array
    {
        return [
            'plain' => ['60000', 60000],
            'comma groups' => ['12,500', 12500],
            'comma groups and cents' => ['1,250,000.75', 1250001],
            'point groups' => ['12.500', 12500],
            'point groups and cents' => ['12.500,50', 12501],
            'spaces' => ["12\u{00A0}500", 12500],
            'apostrophe' => ["12'500", 12500],
            'dollar sign' => ['$60,000', 60000],
            'euro sign after' => ['12.500 €', 12500],
            'currency code' => ['USD 12,500', 12500],
            'cents' => ['99.95', 100],
            'negative' => ['-1,000', -1000],
            'zero' => ['0', 0],
            'number' => [500, 500],
            'nothing' => ['', 0],
            'null' => [null, 0],
            'words' => ['about 500', null],
            'two amounts' => ['500-600', null],
            'wrong groups' => ['12,50,00', null],
            'more than the column holds' => ['9,000,000,000', null],
            'list' => [['1'], 0],
        ];
    }

    public function test_budget_hours_keep_their_fraction(): void
    {
        $this->assertSame('1250.5', TypedBudget::hours('1.250,5'));
        $this->assertSame('1250', TypedBudget::hours('1,250'));
        $this->assertSame('37.5', TypedBudget::hours('37,5'));
        $this->assertSame('0.125', TypedBudget::hours('0.125'));
        $this->assertSame('', TypedBudget::hours(''));
        $this->assertNull(TypedBudget::hours('two weeks'));
    }
}
