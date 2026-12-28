<?php

namespace Unit\app\Domain\Setting\Services;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\Contracts\FileManagerInterface;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeaRepository;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * The temporary switch for the new settings layout: off by default, saved only when sent, read through
 * Setting::usesNewSettingsLayout(). While the settings pages move over, each page reads that one helper;
 * no page does yet, so Company settings doesn't show the switch either.
 */
final class NewSettingsLayoutSwitchTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  array<string, string|false>  $stored
     * @param  array<string, string>  $written
     */
    private function service(array $stored = [], array &$written = []): SettingService
    {
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn ($key) => $stored[$key] ?? false,
            'saveSetting' => function ($key, $value) use (&$written) {
                $written[$key] = $value;

                return true;
            },
        ]);

        return new SettingService(
            $settingsRepo,
            $this->makeEmpty(FileManagerInterface::class),
            $this->make(TicketRepository::class),
            $this->make(IdeaRepository::class),
            $this->make(ProjectRepository::class),
            $this->make(ClientRepository::class),
        );
    }

    /**
     * @dataProvider storedProvider
     */
    public function test_the_new_layout_is_off_unless_switched_on(string|false $stored, bool $expected): void
    {
        $service = $this->service([SettingService::SETTING_NEW_SETTINGS_LAYOUT => $stored]);

        $this->assertSame($expected, $service->usesNewSettingsLayout());
        $this->assertSame($expected, $service->getCompanySettings('')['companySettings']['newSettingsLayout']);
    }

    /**
     * @return array<string, array{string|false, bool}>
     */
    public static function storedProvider(): array
    {
        return [
            'never saved' => [false, false],
            'switched on' => ['1', true],
            'switched off' => ['0', false],
            'anything else' => ['yes', false],
        ];
    }

    /**
     * The switch saves on its own, without the main company details.
     *
     * @dataProvider sentProvider
     */
    public function test_the_switch_is_saved_as_on_or_off(mixed $sent, string $stored): void
    {
        $written = [];
        $saved = $this->service([], $written)->saveCompanySettings(['newSettingsLayout' => $sent]);

        $this->assertTrue($saved);
        $this->assertSame([SettingService::SETTING_NEW_SETTINGS_LAYOUT => $stored], $written);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function sentProvider(): array
    {
        return [
            '"1"' => ['1', '1'],
            'true' => [true, '1'],
            '"0"' => ['0', '0'],
            'false' => [false, '0'],
            '"false"' => ['false', '0'],
        ];
    }

    /**
     * A value that isn't a boolean is refused before anything is saved, so it can't turn the switch off.
     *
     * @dataProvider invalidProvider
     */
    public function test_an_invalid_value_is_refused_before_anything_is_saved(mixed $sent): void
    {
        $written = [];

        try {
            $this->service([], $written)->saveCompanySettings(
                ['newSettingsLayout' => $sent, 'name' => 'Acme', 'language' => 'en-US', 'messageFrequency' => 3600]
            );
            $this->fail('An invalid value must throw a ValidationException.');
        } catch (ValidationException) {
            $this->assertSame([], $written);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidProvider(): array
    {
        return [
            'a word' => ['enabled'],
            'blank' => [''],
            'spaces' => ['  '],
            'null' => [null],
            'an array' => [['1']],
        ];
    }

    public function test_a_save_without_the_switch_leaves_it_alone(): void
    {
        $written = [];
        $this->service([], $written)->saveCompanySettings(['emojiSuggestions' => '1']);

        $this->assertArrayNotHasKey(SettingService::SETTING_NEW_SETTINGS_LAYOUT, $written);
    }

    /**
     * Each page that moves to the new layout reads usesNewSettingsLayout() and adds itself here. Company
     * settings has the toggle.
     */
    public function test_only_the_pages_that_moved_read_the_switch(): void
    {
        $readers = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APP_ROOT.'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/usesNewSettingsLayout|SETTING_NEW_SETTINGS_LAYOUT|newSettingsLayout|companysettings\.ui\.newSettingsLayout/', $source)) {
                $readers[] = substr($file->getPathname(), strlen(APP_ROOT) + 1);
            }
        }
        sort($readers);

        $this->assertSame([
            'app/Domain/Modulemanager/Templates/partials/projectModules.blade.php',
            'app/Domain/Projects/Templates/showProject.blade.php',
            'app/Domain/Setting/Services/Setting.php',
            'app/Domain/Setting/Templates/editCompanySettings.blade.php',
        ], $readers);
    }
}
