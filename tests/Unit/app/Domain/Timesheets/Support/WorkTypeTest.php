<?php

declare(strict_types=1);

namespace Unit\app\Domain\Timesheets\Support;

use Leantime\Domain\Timesheets\Support\WorkType;
use Unit\TestCase;

/** Which type of work a stored value is shown as. */
final class WorkTypeTest extends TestCase
{
    private const KINDS = [
        'GENERAL_BILLABLE' => 'label.general_billable',
        'DEVELOPMENT' => 'label.development',
    ];

    /** @dataProvider storedTypes */
    public function test_a_stored_type_is_shown_as_its_type(mixed $stored, string $shown): void
    {
        $this->assertSame($shown, WorkType::shownAs($stored, self::KINDS));
        $this->assertSame(self::KINDS[$shown], WorkType::label($stored, self::KINDS));
    }

    /** @return array<string, array{mixed, string}> */
    public static function storedTypes(): array
    {
        return [
            'the type' => ['DEVELOPMENT', 'DEVELOPMENT'],
            'the type in lower case' => ['development', 'DEVELOPMENT'],
            'its label' => ['label.development', 'DEVELOPMENT'],
            'its label in another case' => ['Label.Development', 'DEVELOPMENT'],
            'a made-up type' => ['Consulting', 'GENERAL_BILLABLE'],
            'an empty type' => ['', 'GENERAL_BILLABLE'],
            'no type' => [null, 'GENERAL_BILLABLE'],
        ];
    }
}
