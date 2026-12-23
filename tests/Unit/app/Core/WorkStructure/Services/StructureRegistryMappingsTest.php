<?php

namespace Unit\app\Core\WorkStructure\Services;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;
use Leantime\Core\WorkStructure\Models\StructureMapping;
use Leantime\Core\WorkStructure\Repositories\WorkStructureRepository;
use Leantime\Core\WorkStructure\Services\StructureRegistry;
use Unit\TestCase;

/**
 * registerMappings() runs on every request (plugins declare their mappings at startup), so it has to
 * be cheap once the mappings are stored, and still add the ones that are missing.
 */
final class StructureRegistryMappingsTest extends TestCase
{
    private const MAPPINGS = [
        ['sourceTypeKey' => 'output', 'targetTypeKey' => 'milestone', 'mappingType' => 'generates'],
        ['sourceTypeKey' => 'activity', 'targetTypeKey' => 'task', 'mappingType' => 'generates'],
        ['sourceTypeKey' => 'outcome', 'targetTypeKey' => 'goal', 'mappingType' => 'generates'],
    ];

    private SQLiteConnection $connection;

    private WorkStructureRepository $repo;

    private StructureRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_work_structure_elements (id INTEGER PRIMARY KEY, structure_id INTEGER, type_key VARCHAR(50), label VARCHAR(100), description TEXT, domain_reference VARCHAR(255), sort_order INTEGER DEFAULT 0, meta TEXT, created_at DATETIME, UNIQUE (structure_id, type_key))');
        $this->connection->statement('CREATE TABLE zp_work_structure_mappings (id INTEGER PRIMARY KEY, source_structure_id INTEGER, source_element_id INTEGER, target_structure_id INTEGER, target_element_id INTEGER, mapping_type VARCHAR(50), meta TEXT, UNIQUE (source_structure_id, source_element_id, target_structure_id))');

        // Structure 1 has milestones, to-dos and goals; structure 2 has activities, outputs and outcomes.
        // Structure 3 has a goal only.
        $this->connection->table('zp_work_structure_elements')->insert([
            ['id' => 1, 'structure_id' => 1, 'type_key' => 'milestone', 'label' => 'Milestone'],
            ['id' => 2, 'structure_id' => 1, 'type_key' => 'task', 'label' => 'Task'],
            ['id' => 3, 'structure_id' => 1, 'type_key' => 'goal', 'label' => 'Goal'],
            ['id' => 5, 'structure_id' => 2, 'type_key' => 'activity', 'label' => 'Activity'],
            ['id' => 6, 'structure_id' => 2, 'type_key' => 'output', 'label' => 'Output'],
            ['id' => 7, 'structure_id' => 2, 'type_key' => 'outcome', 'label' => 'Outcome'],
            ['id' => 9, 'structure_id' => 3, 'type_key' => 'goal', 'label' => 'Goal'],
        ]);

        // The registry only asks whether the tables exist.
        Schema::swap(new class
        {
            public function hasTable(string $table): bool
            {
                return true;
            }
        });

        $this->repo = (new \ReflectionClass(WorkStructureRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(WorkStructureRepository::class, 'db'))->setValue($this->repo, $this->connection);

        $this->registry = new StructureRegistry($this->repo);
    }

    public function test_stored_mappings_are_checked_with_a_single_query(): void
    {
        $this->registry->registerMappings(2, 1, self::MAPPINGS);

        $this->assertSame(1, $this->queriesOf(fn () => $this->registry->registerMappings(2, 1, self::MAPPINGS)));
        $this->assertCount(3, $this->repo->getMappings(2, 1));
    }

    public function test_the_first_registration_stores_every_mapping_with_its_elements(): void
    {
        $this->registry->registerMappings(2, 1, self::MAPPINGS);

        $this->assertSame([[5, 2], [6, 1], [7, 3]], $this->storedPairs(2, 1));
    }

    /** A plugin update can declare one more mapping: it is stored, and the earlier ones are not repeated. */
    public function test_a_mapping_added_later_is_stored(): void
    {
        $this->registry->registerMappings(2, 1, array_slice(self::MAPPINGS, 0, 2));
        $this->registry->registerMappings(2, 1, self::MAPPINGS);

        $this->assertSame([[5, 2], [6, 1], [7, 3]], $this->storedPairs(2, 1));
    }

    public function test_a_mapping_that_was_deleted_is_stored_again(): void
    {
        $this->registry->registerMappings(2, 1, self::MAPPINGS);
        $this->connection->table('zp_work_structure_mappings')->where('source_element_id', 5)->delete();

        $this->registry->registerMappings(2, 1, self::MAPPINGS);

        $this->assertCount(3, $this->repo->getMappings(2, 1));
    }

    /** The same source element can map to several structures, once each. */
    public function test_a_mapping_to_one_structure_does_not_count_for_another(): void
    {
        $this->registry->registerMappings(2, 1, self::MAPPINGS);
        $this->registry->registerMappings(2, 3, [
            ['sourceTypeKey' => 'outcome', 'targetTypeKey' => 'goal'],
            ['sourceTypeKey' => 'outcome', 'targetTypeKey' => 'goal'],
        ]);

        $this->assertSame([[7, 9]], $this->storedPairs(2, 3));
    }

    public function test_entries_with_an_unknown_element_are_skipped(): void
    {
        $this->registry->registerMappings(2, 1, [
            ['sourceTypeKey' => 'nothing', 'targetTypeKey' => 'goal'],
            ['sourceTypeKey' => 'nothing', 'targetTypeKey' => 'task'],
            ['sourceTypeKey' => 'output', 'targetTypeKey' => 'nothing'],
            ['sourceTypeKey' => 'output', 'targetTypeKey' => 'milestone'],
        ]);

        $this->assertSame([[6, 1]], $this->storedPairs(2, 1));
    }

    private function queriesOf(callable $action): int
    {
        $this->connection->flushQueryLog();
        $this->connection->enableQueryLog();
        $action();

        return count($this->connection->getQueryLog());
    }

    /**
     * @return array<int, array{int, int}> [source element id, target element id], sorted
     */
    private function storedPairs(int $source, int $target): array
    {
        $pairs = array_map(
            fn (StructureMapping $mapping): array => [$mapping->sourceElementId, $mapping->targetElementId],
            $this->repo->getMappings($source, $target)
        );
        sort($pairs);

        return $pairs;
    }
}
