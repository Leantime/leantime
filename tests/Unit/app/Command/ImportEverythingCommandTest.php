<?php

namespace Unit\app\Command;

use Leantime\Command\ImportEverythingCommand;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Domain\Connector\Services\FullImportRun;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Unit\TestCase;

/**
 * system:import says what it deletes before it asks.
 */
final class ImportEverythingCommandTest extends TestCase
{
    private FullImportRun&MockObject $import;

    protected function setUp(): void
    {
        parent::setUp();

        $this->import = $this->createMock(FullImportRun::class);
        $this->import->method('check')->willReturn(['counts' => ['projects' => 9], 'unknown' => [], 'missingRoles' => ['Guest' => [3 => 3]], 'admins' => ['Ben']]);
        $this->import->method('replaced')->willReturn(['projects' => 1, 'todos' => 7]);
        app()->instance(FullImportRun::class, $this->import);
        $address = $this->createMock(TrustedAppUrl::class);
        $address->method('get')->willReturn((string) config('app.url'));
        app()->instance(TrustedAppUrl::class, $address);
    }

    private function tester(): CommandTester
    {
        $command = new ImportEverythingCommand;
        $command->setLaravel(app());
        $command->setApplication(new \Symfony\Component\Console\Application);

        return new CommandTester($command);
    }

    public function test_it_names_the_numbers_and_stops_at_no(): void
    {
        $this->import->expects($this->never())->method('run');
        $tester = $this->tester()->setInputs(['no']);

        $this->assertSame(Command::FAILURE, $tester->execute(['file' => __FILE__]));
        $this->assertStringContainsString('projects: 1, to-dos: 7', preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertStringNotContainsString('import_everything', $tester->getDisplay());
    }

    public function test_force_doesnt_ask_but_still_names_them(): void
    {
        $this->import->expects($this->once())->method('run')->willReturn(['skipped' => [], 'missingRoles' => [], 'foundRoles' => [], 'uploadsLeftOut' => []]);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['file' => __FILE__, '--force' => true]));
        $this->assertStringContainsString('projects: 1, to-dos: 7', $tester->getDisplay());
    }
}
