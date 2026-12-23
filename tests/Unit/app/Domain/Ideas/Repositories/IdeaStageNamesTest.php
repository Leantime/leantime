<?php

namespace Unit\app\Domain\Ideas\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeasRepository;
use PDO;
use Unit\TestCase;

/**
 * The column names a project's idea boards show: the language file's defaults, with the names
 * the project gave them. They are read for the project asked for, not the session's project,
 * because an assistant can work on any project the person can see.
 */
final class IdeaStageNamesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private Connection $db;

    private const DEFAULTS = [
        'status.ideation' => 'New Idea',
        'status.discovery' => 'Discovery',
        'status.delivering' => 'Delivering',
        'status.inreview' => 'In Review',
        'status.accepted' => 'Accepted',
        'status.deferred' => 'Deferred',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->getSchemaBuilder()->create('zp_settings', function ($table): void {
            $table->string('key', 175)->primary();
            $table->text('value')->nullable();
        });
    }

    private function repository(): IdeasRepository
    {
        return new IdeasRepository(
            $this->make(DbCore::class, ['getConnection' => fn (): Connection => $this->db]),
            $this->make(LanguageCore::class, ['__' => fn (string $key) => self::DEFAULTS[$key] ?? $key]),
            $this->make(DatabaseHelper::class),
        );
    }

    public function test_a_project_without_renamed_columns_gets_the_default_names(): void
    {
        $this->assertSame([
            'idea' => 'New Idea',
            'research' => 'Discovery',
            'prototype' => 'Delivering',
            'validation' => 'In Review',
            'implemented' => 'Accepted',
            'deferred' => 'Deferred',
        ], $this->repository()->getStageNames(9));
    }

    public function test_renamed_columns_are_read_for_the_project_asked_for(): void
    {
        session(['currentProject' => 4]);
        $this->db->table('zp_settings')->insert([
            ['key' => 'projectsettings.9.idealabels', 'value' => serialize(['validation' => 'Board review', 'implemented' => '  ', 0 => 'broken key'])],
            ['key' => 'projectsettings.4.idealabels', 'value' => serialize(['validation' => 'Other project'])],
        ]);

        $names = $this->repository()->getStageNames(9);

        $this->assertSame('Board review', $names['validation'], 'the name project 9 gave the column, not the session project\'s');
        $this->assertSame('Accepted', $names['implemented'], 'a column renamed to nothing keeps its default name');
        $this->assertSame(['idea', 'research', 'prototype', 'validation', 'implemented', 'deferred'], array_keys($names), 'unknown keys are left out');
    }
}
