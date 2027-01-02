<?php

namespace Unit\app\Domain\Calendar\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Calendar\Repositories\Calendar as CalendarRepository;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Setting\Repositories\Setting;
use Unit\TestCase;

/**
 * editEvent() is used by the edit screen (a checkbox: "on" or nothing), CalDAV ("true" or
 * nothing), JSON-RPC and MCP (true/false, partial updates). Any allDay key used to mean
 * all day, so sending allDay=false turned an event into an all-day one, and a partial update
 * failed on the fields it left out.
 */
final class EditEventTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const STORED = ['id' => 5, 'userId' => 1, 'description' => 'Dentist', 'dateFrom' => '2026-12-12 17:00:00', 'dateTo' => '2026-12-12 18:00:00', 'allDay' => 'true'];

    /** @var array<int, array<string, mixed>> What reached the repository. */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 1, 'usersettings.timezone' => 'UTC']);
        app()->forgetInstance(DateTimeHelper::class);
        $this->saved = [];
    }

    public function test_all_day_is_read_as_a_value(): void
    {
        $service = $this->service();

        foreach (['on', 'true', true, 'false', false, '0'] as $value) {
            $service->editEvent(['id' => 5, 'description' => 'Dentist', 'allDay' => $value]);
        }

        $this->assertSame(['true', 'true', 'true', 'false', 'false', 'false'], array_column($this->saved, 'allDay'));
    }

    public function test_left_out_all_day_means_not_all_day_and_null_keeps_the_stored_setting(): void
    {
        $service = $this->service();

        // An unticked checkbox sends nothing.
        $service->editEvent(['id' => 5, 'description' => 'Dentist']);
        // MCP sends null when the assistant didn't mention it.
        $service->editEvent(['id' => 5, 'description' => 'Dentist', 'allDay' => null]);

        $this->assertSame(['false', 'true'], array_column($this->saved, 'allDay'));
    }

    public function test_fields_left_out_keep_their_stored_value(): void
    {
        $this->service()->editEvent(['id' => 5, 'allDay' => null, 'dateFrom' => '2026-12-12 17:30:00']);

        $this->assertSame('Dentist', $this->saved[0]['description']);
        $this->assertSame('2026-12-12 17:30:00', $this->saved[0]['dateFrom']);
        $this->assertSame('2026-12-12 18:00:00', $this->saved[0]['dateTo'], 'a stored date is kept as stored, not converted again');
    }

    public function test_an_end_before_the_start_is_refused(): void
    {
        // Stored: 17:00-18:00. Moving only the start past the stored end would reverse it.
        $this->assertFalse($this->service()->editEvent(['id' => 5, 'allDay' => null, 'dateFrom' => '2026-12-12 19:00:00']));
        $this->assertSame([], $this->saved);
    }

    /**
     * Sending an empty title is refused; leaving it out keeps the stored one, even when an older
     * event has none, so its dates can still be moved.
     */
    public function test_an_empty_title_is_refused_but_a_missing_one_keeps_the_stored_title(): void
    {
        $this->assertFalse($this->service()->editEvent(['id' => 5, 'allDay' => null, 'description' => ' ']));
        $this->assertSame([], $this->saved);

        $this->assertTrue($this->service(['description' => ''] + self::STORED)->editEvent(['id' => 5, 'allDay' => null, 'dateFrom' => '2026-12-12 16:00:00']));
        $this->assertSame('2026-12-12 16:00:00', $this->saved[0]['dateFrom']);
        $this->assertSame('', $this->saved[0]['description']);
    }

    /**
     * @param  array<string, mixed>  $stored  The event as stored.
     */
    private function service(array $stored = self::STORED): Calendar
    {
        $service = new Calendar(
            calendarRepo: $this->make(CalendarRepository::class, [
                'getEvent' => fn (): array => $stored,
                'editEvent' => function (array $values): void {
                    $this->saved[] = $values;
                },
            ]),
            language: $this->make(Language::class),
            settingsRepo: $this->make(Setting::class),
            config: $this->make(Environment::class),
            outboundHttpClient: $this->make(OutboundHttpClient::class),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }
}
