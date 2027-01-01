<?php

namespace Unit\app\Domain\Calendar\Tools;

use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Calendar\Tools\GetICalUrlTool;
use Unit\TestCase;

/**
 * Without an iCal URL the tool says where to make one in Leantime, not a tool that doesn't exist.
 */
final class GetICalUrlToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_no_url_yet_says_where_to_make_one(): void
    {
        $calendar = $this->make(Calendar::class, [
            'getICalUrl' => function (): string {
                throw new MissingParameterException('User has no iCal feed configured');
            },
        ]);

        $text = (string) (new GetICalUrlTool($calendar))->handle()->content();

        $this->assertStringContainsString('open My Calendar, select Export, then Generate iCal URL', $text);
        $this->assertStringNotContainsString('generateIcalHash', $text);
    }
}
