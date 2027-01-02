<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Domain\Connector\Exceptions\ImportStepException;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportPreview;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\ImportSteps;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * The import steps refuse pages built for another upload, entity or table, and say which step
 * to start again from.
 */
final class ImportStepsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed> What the check step handed ReviewFixes::fromRequest(). */
    private array $fixRequest = [];

    /**
     * @param  array<string, mixed>  $integrations  Methods of the Integrations stub.
     * @param  array<string, mixed>  $projects  Methods of the Projects stub.
     * @param  array<string, mixed>  $connector  Methods of the Connector stub.
     * @param  array<string, mixed>  $importReview  Methods of the ImportReview stub.
     * @param  array<string, mixed>  $presets  Methods of the Presets stub.
     * @param  array<string, mixed>  $structure  Over the review's structure (a board's lists).
     * @param  array<string, mixed>  $review  Over the review (flags, problems, listsAsk).
     */
    private function steps(array $integrations = [], array $projects = [], array $fixChoices = ['open' => [], 'applied' => []], array $connector = [], array $importReview = [], array $presets = [], array $structure = [], array $review = []): ImportSteps
    {
        return new ImportSteps(
            $this->make(Integrations::class, $integrations + [
                'resolveImportEntity' => 'tickets',
                'resolveProviderFields' => ['Title', 'Owner'],
                'getAvailableEntities' => ['tickets' => ['name' => 'To-Dos']],
                'getEntityFields' => [],
                'getCachedImportToken' => 'token',
                'forgetCachedImportPayload' => null,
            ]),
            $this->make(Connector::class, $connector + [
                'getEntityGuide' => [],
                'getFieldMappings' => [],
            ]),
            $this->make(Projects::class, $projects + ['getAllProjects' => []]),
            $this->make(ReviewFixes::class, ['fromRequest' => function (array $params): array {
                $this->fixRequest = $params;

                return [];
            }]),
            $this->make(Presets::class, $presets + ['recognise' => null, 'keyColumn' => null, 'refColumn' => null]),
            $this->make(ImportReview::class, $importReview + ['review' => $review + [
                'flags' => [],
                'problems' => ['general' => [], 'cells' => [], 'fixable' => []],
                'projectMissing' => false,
                'table' => [],
                'fixChoices' => $fixChoices,
                'importedBefore' => [],
                'importedBeforeMilestones' => [],
                'beforeChoice' => '',
                'structure' => $structure + ['epics' => 0, 'epicTypes' => [], 'subtaskTypes' => [], 'newSprints' => []],
                'undecided' => ($structure['lists'] ?? []) !== [] && ($structure['listChoice'] ?? '') === '',
            ]]),
            $this->make(ImportPreview::class, ['build' => ['todos' => [], 'todoCount' => 0, 'subtaskCount' => 0, 'milestones' => [], 'sprints' => []]]),
        );
    }

    /**
     * A provider with one upload ('upload-1') and one table.
     */
    private function provider(bool $currentUpload = true, ?ImportTable $table = null): object
    {
        $table ??= new ImportTable('csv', ['Title', 'Owner'], [['Title' => '', 'Owner' => 'Ann'], ['Title' => 'Second', 'Owner' => 'Bo']]);

        return new FakeImportProvider($currentUpload, $table);
    }

    private function integration(int $id = 7): IntegrationModel
    {
        $integration = new IntegrationModel;
        $integration->id = $id;

        return $integration;
    }

    /**
     * Runs a step and returns the exception it threw.
     */
    private function refusal(callable $step): ImportStepException
    {
        try {
            $step();
        } catch (ImportStepException $e) {
            return $e;
        }
        $this->fail('The step went on instead of starting again.');
    }

    public function test_the_matching_step_shows_an_example_per_column_and_the_projects_by_name(): void
    {
        $page = $this->steps(projects: ['getAllProjects' => [['id' => 2, 'name' => 'beta'], ['id' => 1, 'name' => 'Alpha']]])
            ->matchingStep([], $this->provider(), $this->integration());

        $this->assertSame(['Title' => 'Second', 'Owner' => 'Ann'], $page['examples'], 'the first filled value of each column');
        $this->assertSame(['Alpha', 'beta'], array_column($page['importProjects'], 'name'));
        $this->assertSame('To-Dos', $page['entityName']);
        $this->assertSame(['importUpload' => 'upload-1', 'importEntity' => 'tickets', 'importTable' => 'v-Title,Owner'], $page['importContext']);
    }

    public function test_back_from_the_check_step_shows_the_matching_project_and_tool_the_person_had(): void
    {
        $trello = ['id' => 'trello-csv', 'name' => 'Trello'];
        $steps = $this->steps(
            ['getEntityFields' => ['headline' => ['name' => 'Title'], 'editorId' => ['name' => 'Assigned To']]],
            connector: ['getFieldMappings' => [
                ['sourceField' => 'Title', 'leantimeField' => 'headline'],
                ['sourceField' => 'Owner', 'leantimeField' => Connector::KEEP_IN_DESCRIPTION],
                // A column this file doesn't have, and a field to-dos don't have.
                ['sourceField' => 'Gone', 'leantimeField' => 'editorId'],
                ['sourceField' => 'Title', 'leantimeField' => 'firstname'],
            ]],
            presets: ['recognise' => $trello],
        );

        $samePage = ['importUpload' => 'upload-1', 'importEntity' => 'tickets', 'importTable' => 'v-Title,Owner', 'backToMatching' => '1'];
        $page = $steps->matchingStep($samePage + ['importProjectId' => '3', 'presetId' => 'trello-csv'], $this->provider(), $this->integration());

        $this->assertSame(['Title' => 'headline', 'Owner' => Connector::KEEP_IN_DESCRIPTION], $page['restored']);
        $this->assertSame([3, 'trello-csv'], [$page['chosenProjectId'], $page['presetId']], 'the project chosen and the tool\'s translations go along again');
        $this->assertNull($steps->matchingStep($samePage + ['presetId' => 'jira'], $this->provider(), $this->integration())['presetId'], 'only the tool this file is from');

        // A check page from before another tab changed the heading row, the entity or the upload.
        foreach (['importTable' => 'v-Other', 'importEntity' => 'milestones', 'importUpload' => 'upload-0'] as $name => $stale) {
            $page = $steps->matchingStep([$name => $stale] + $samePage + ['importProjectId' => '3', 'presetId' => 'trello-csv'], $this->provider(), $this->integration());
            $this->assertSame([null, null, null], [$page['restored'], $page['chosenProjectId'], $page['presetId']], "a stale $name restores nothing");
        }
        $this->assertNull($steps->matchingStep(['importProjectId' => '3'], $this->provider(), $this->integration())['chosenProjectId'], 'nor a post that doesn\'t say which page it was');

        // Every column set to "Don't import" posts no matching: that stays, not a fresh one.
        $none = $this->steps(presets: ['recognise' => $trello])->matchingStep($samePage, $this->provider(), $this->integration());
        $this->assertSame([], $none['restored']);
        $fresh = $this->steps()->matchingStep(['importUpload' => 'upload-1', 'importEntity' => 'tickets', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());
        $this->assertNull($fresh['restored'], 'the entity step\'s own post is a fresh matching');
        $this->assertNull($steps->matchingStep([], $this->provider(), $this->integration())['presetId'], 'not matched with the tool yet');
        $this->assertSame('trello-csv', $steps->matchingStep([], $this->provider(), $this->integration(), true)['presetId']);
    }

    public function test_the_check_step_starts_with_leantimes_choices_only_when_coming_from_the_matching_page(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $started = [];
        $pick = [ReviewFixes::fixKey('Owner', 'Ann, Bo') => ['column' => 'Owner', 'from' => 'Ann, Bo', 'to' => 'ann@example.com']];
        $steps = $this->steps(importReview: ['startingChoices' => function (?array $preset, array $fields, array $values, string $entity) use (&$started, $pick): array {
            $started[] = [$preset, $entity];

            return $pick;
        }]);
        $form = ['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'presetId' => 'nope'];

        $steps->checkStep($form + ['fromMatching' => '1'], $this->provider(), $this->integration());
        $this->assertSame([[null, 'tickets']], $started, 'a preset this install doesn\'t have adds no translations');
        $this->assertSame($pick, $this->fixRequest['fixes']);

        // From the check step itself: a choice undone there isn't made again.
        $steps->checkStep($form, $this->provider(), $this->integration());
        $this->assertCount(1, $started);
        $this->assertArrayNotHasKey('fixes', $this->fixRequest);
    }

    public function test_a_matching_page_for_headings_the_table_no_longer_has_gets_a_fingerprint_no_table_has(): void
    {
        $page = $this->steps(['resolveProviderFields' => ['Old heading']])->matchingStep([], $this->provider(), $this->integration());

        $this->assertSame('stale', $page['importContext']['importTable']);
    }

    public function test_a_replaced_file_starts_again_from_the_upload(): void
    {
        $e = $this->refusal(fn (): array => $this->steps()->matchingStep([], $this->provider(currentUpload: false), $this->integration()));

        $this->assertSame('notification.import_file_replaced', $e->notificationKey);
        $this->assertSame('connect', $e->restartStep);
    }

    public function test_no_entity_starts_again_with_the_same_integration(): void
    {
        $e = $this->refusal(fn (): array => $this->steps(['resolveImportEntity' => null])->matchingStep([], $this->provider(), $this->integration(9)));

        $this->assertSame('notification.import_entity_not_set', $e->notificationKey);
        $this->assertSame(9, $e->integrationId);
    }

    public function test_a_page_from_another_upload_checks_nothing(): void
    {
        session(['currentImportEntity' => 'tickets']);

        $e = $this->refusal(fn (): array => $this->steps()->checkStep(['importUpload' => 'upload-0'], $this->provider(), $this->integration()));

        $this->assertSame('notification.import_changed_in_other_tab', $e->notificationKey);
    }

    public function test_a_page_for_another_heading_row_goes_back_to_the_matching(): void
    {
        session(['currentImportEntity' => 'tickets']);

        $e = $this->refusal(fn (): array => $this->steps()->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Other'], $this->provider(), $this->integration(5)));

        $this->assertSame('notification.import_table_changed', $e->notificationKey);
        $this->assertSame('fields', $e->restartStep);
        $this->assertSame(5, $e->integrationId);
    }

    public function test_a_current_page_is_checked_and_keeps_only_the_matching_fields(): void
    {
        session(['currentImportEntity' => 'tickets']);

        $page = $this->steps()->checkStep(
            ['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'field_0' => 'headline', 'undoFix' => 'x', 'fixes' => []],
            $this->provider(),
            $this->integration()
        );

        // With Leantime's own answers for epics, new sprints and rows imported before, which "Ready" says and Customize changes.
        $this->assertSame(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'field_0' => 'headline', 'importEpics' => 'milestones', 'newSprints' => 'create', 'importedBefore' => 'update', 'completedTasks' => 'done'], $page['matchParams']);
        $this->assertSame('ready', $page['checkView']);
        $this->assertSame('token', $page['importToken']);
    }

    public function test_a_file_that_is_gone_starts_again_from_the_upload(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $gone = new FakeImportProvider(true, null);

        $e = $this->refusal(fn (): array => $this->steps()->checkStep([], $gone, $this->integration()));

        $this->assertSame('notification.import_file_gone', $e->notificationKey);
    }

    public function test_nothing_to_import_starts_again_from_the_upload(): void
    {
        $e = $this->refusal(fn (): array => $this->steps(['claimCachedImportPayload' => ['values' => [], 'fields' => [], 'entity' => 'tickets']])->importStep('used-token'));

        $this->assertSame('notification.import_nothing_to_import', $e->notificationKey);
        $this->assertSame('connect', $e->restartStep);
    }

    public function test_questions_come_one_kind_at_a_time_in_order_and_optional_fills_wait_for_customize(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $choice = fn (string $kind, string $from, bool $optional = false): array => ['key' => md5($kind.$from), 'kind' => $kind, 'from' => $from, 'optional' => $optional, 'skip' => null];

        $page = $this->steps(fixChoices: ['open' => [
            $choice('effort', '4'),
            $choice('person', '', true),
            $choice('status', 'Waiting'),
            $choice('person', 'Zed Nobody'),
        ], 'applied' => []])->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());

        $this->assertSame('question', $page['checkView']);
        $this->assertSame(['person', 'status', 'effort'], array_keys($page['questions']), 'people first, then statuses, then effort');
        $this->assertSame(['Zed Nobody'], array_column($page['questions']['person'], 'from'), 'filling empty cells is not a question');
        $this->assertNull($page['preview'], 'no preview while questions are open');
    }

    public function test_while_a_question_is_open_the_reviewed_rows_are_not_kept_for_import(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $forgotten = 0;
        $integrations = ['forgetCachedImportPayload' => function () use (&$forgotten): void {
            $forgotten++;
        }];
        $open = ['open' => [['key' => 'k', 'kind' => 'status', 'from' => 'Waiting', 'optional' => false, 'skip' => null]], 'applied' => []];
        $page = $this->steps($integrations, fixChoices: $open)->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());

        $this->assertSame('', $page['importToken'], 'no token to import with');
        $this->assertSame(1, $forgotten, 'and the stored rows are dropped, so a token fetched another way imports nothing');

        // Only optional fills open: nothing to answer, the rows stay ready.
        $forgotten = 0;
        $optional = ['open' => [['key' => 'k', 'kind' => 'person', 'from' => '', 'optional' => true, 'skip' => null]], 'applied' => []];
        $page = $this->steps($integrations, fixChoices: $optional)->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());
        $this->assertSame('token', $page['importToken']);
        $this->assertSame(0, $forgotten);
    }

    public function test_back_asks_the_question_before_again(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $key = str_repeat('a', 32);

        $page = $this->steps()->checkStep([
            'importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner',
            'asked' => ['person' => $key, 'status' => str_repeat('b', 32), 'bogus' => 'x'],
            'fixes' => [$key => ['column' => 'Owner', 'from' => 'Zed', 'to' => 'ben@example.com']],
            'choose' => [str_repeat('c', 32) => ['column' => 'Points', 'from' => '4', 'to' => '5']],
            'backTo' => 'status',
        ], $this->provider(), $this->integration());

        $this->assertSame(['person' => [$key]], $page['asked'], 'the status answers are asked again; an unknown kind is dropped');
        $this->assertArrayNotHasKey('choose', $this->fixRequest, 'what was picked on the screen Back left isn\'t saved');
    }

    public function test_answers_on_a_question_still_open_are_all_asked_again_by_back(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $zed = md5('personZed');
        $amy = md5('personAmy');
        $waiting = md5('statusWaiting');
        $base = ['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'];
        $applied = fn (string $key, string $kind, string $from): array => ['key' => $key, 'kind' => $kind, 'from' => $from, 'optional' => false];
        $open = fn (string $key, string $kind, string $from): array => ['key' => $key, 'kind' => $kind, 'from' => $from, 'optional' => false, 'skip' => null];

        // People: Amy → Carol is taken, Zed → Ben is refused, so the question stays open.
        $page = $this->steps(fixChoices: ['open' => [$open($zed, 'person', 'Zed')], 'applied' => [$applied($amy, 'person', 'Amy')]])->checkStep(
            $base + ['questionKind' => 'person', 'choose' => [$zed => ['to' => 'ben'], $amy => ['to' => 'carol']]], $this->provider(), $this->integration());
        $this->assertSame([], $page['asked']);
        $this->assertSame(['person' => [$amy]], $page['answering']);

        // Zed → Dan: people are done, both answers count as that question's.
        $page = $this->steps(fixChoices: ['open' => [$open($waiting, 'status', 'Waiting')], 'applied' => [$applied($amy, 'person', 'Amy'), $applied($zed, 'person', 'Zed')]])->checkStep(
            $base + ['questionKind' => 'person', 'answering' => ['person' => $amy], 'choose' => [$zed => ['to' => 'dan']]], $this->provider(), $this->integration());
        $this->assertSame(['person' => [$amy, $zed]], $page['asked']);
        $this->assertSame([], $page['answering']);

        // Back from the status question asks Zed and Amy again, not only Zed.
        $this->steps()->checkStep($base + [
            'asked' => ['person' => $amy.','.$zed],
            'fixes' => [$amy => ['column' => 'Owner', 'from' => 'Amy', 'to' => 'carol'], $zed => ['column' => 'Owner', 'from' => 'Zed', 'to' => 'dan']],
            'backTo' => 'person',
        ], $this->provider(), $this->integration());
        $this->assertSame([], $this->fixRequest['fixes'] ?? [], 'both people answers are asked again');
    }

    public function test_choices_changed_under_customize_are_not_counted_as_questions_asked(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $priority = md5('priorityHighest');
        $fix = ['key' => $priority, 'kind' => 'priority', 'from' => 'Highest', 'optional' => false];

        // Customize sends every choice made, a preset's translations included.
        $page = $this->steps(fixChoices: ['open' => [], 'applied' => [$fix]])->checkStep(
            ['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'choose' => [$priority => ['to' => '']]],
            $this->provider(), $this->integration());

        $this->assertSame([], $page['asked'], 'no question was asked about it');
    }

    public function test_a_question_that_opens_again_is_asked_in_its_place_with_its_answers_kept(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $project = md5('projectWebsite');
        $amy = md5('personAmy');
        $zed = md5('personZed');
        $waiting = md5('statusWaiting');

        // A project changed under Customize: Zed's person can't open it, so People opens again.
        $page = $this->steps(fixChoices: [
            'open' => [['key' => $zed, 'kind' => 'person', 'from' => 'Zed', 'optional' => false, 'skip' => null]],
            'applied' => [['key' => $amy, 'kind' => 'person', 'from' => 'Amy', 'optional' => false]],
        ])->checkStep([
            'importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner',
            'asked' => ['project' => $project, 'person' => $amy.','.$zed, 'status' => $waiting],
        ], $this->provider(), $this->integration());

        $this->assertSame(['project' => [$project], 'status' => [$waiting]], $page['asked'], 'People no longer counts as answered');
        $this->assertSame(['person' => [$amy, $zed]], $page['answering'], 'its answers wait, and Back from the next question asks them all again');
        $this->assertSame([2, 'project'], [$page['questionNumber'], $page['previousQuestion']], 'Question 2 of 3, and Back goes to the project question');
    }

    public function test_customize_stays_open_even_with_nothing_to_ask(): void
    {
        session(['currentImportEntity' => 'tickets']);

        $page = $this->steps()->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'checkView' => 'customize'], $this->provider(), $this->integration());

        $this->assertSame('customize', $page['checkView']);
    }

    public function test_a_boards_lists_are_asked_about_first_and_back_asks_again(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $base = ['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'];
        $waiting = md5('statusWaiting');
        $open = ['open' => [['key' => $waiting, 'kind' => 'status', 'from' => 'Waiting', 'optional' => false, 'skip' => null]], 'applied' => []];

        // Not chosen yet: the lists question comes before the status question.
        $page = $this->steps(fixChoices: $open, structure: ['lists' => ['Spring', 'Waiting'], 'listsKnown' => false, 'listChoice' => ''])
            ->checkStep($base, $this->provider(), $this->integration());
        $this->assertSame(['lists', true, ''], [$page['checkView'], $page['listsQuestion'], $page['importToken']]);
        $this->assertArrayNotHasKey('importLists', $page['matchParams'], 'nothing is chosen for the person');

        // Chosen: the status question is the second, and Back goes to the lists question.
        $page = $this->steps(fixChoices: $open, structure: ['lists' => ['Spring', 'Waiting'], 'listsKnown' => false, 'listChoice' => 'statuses'])
            ->checkStep($base + ['importLists' => 'statuses'], $this->provider(), $this->integration());
        $this->assertSame(['question', 2, 'lists', true], [$page['checkView'], $page['questionNumber'], $page['previousQuestion'], $page['listsQuestion']]);
        $this->assertSame('statuses', $page['matchParams']['importLists']);

        // Back: the lists question again, and the answers after it with it.
        $person = md5('personZed');
        $page = $this->steps(structure: ['lists' => ['Spring', 'Waiting'], 'listsKnown' => false, 'listChoice' => ''])->checkStep($base + [
            'importLists' => 'statuses', 'backTo' => 'lists', 'asked' => ['person' => $person],
            'fixes' => [$person => ['column' => 'Owner', 'from' => 'Zed', 'to' => 'ben']],
        ], $this->provider(), $this->integration());
        $this->assertArrayNotHasKey('importLists', $page['matchParams']);
        $this->assertSame([], $page['asked']);
        $this->assertSame([], $this->fixRequest['fixes']);
    }

    public function test_a_problem_no_question_answers_comes_before_the_lists_question(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $ask = 'Choose what the board\'s lists are.';

        $page = $this->steps(structure: ['lists' => ['Spring'], 'listsKnown' => false, 'listChoice' => ''], review: [
            'listsAsk' => $ask,
            'flags' => ['The Title column is missing.', $ask],
            'problems' => ['general' => ['The Title column is missing.', $ask], 'cells' => [], 'fixable' => []],
        ])->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());

        $this->assertNotSame('lists', $page['checkView']);
        $this->assertSame(['The Title column is missing.'], $page['generalProblems'], 'the lists question isn\'t listed as a problem');
        $this->assertSame(['The Title column is missing.'], $page['flags']);
    }

    public function test_a_status_no_row_uses_is_not_shown_as_a_choice(): void
    {
        session(['currentImportEntity' => 'tickets']);
        $applied = [
            ['column' => 'Status', 'from' => 'Old ideas', 'to' => 'kind:new', 'kind' => 'status', 'key' => 'Status|Old ideas'],
            ['column' => 'Status', 'from' => 'To Do', 'to' => 'kind:new', 'kind' => 'status', 'key' => 'Status|To Do'],
        ];

        $page = $this->steps(fixChoices: ['open' => [], 'applied' => $applied], structure: ['unusedStatuses' => ['Old ideas']])
            ->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());

        $this->assertSame([true, false], array_column($page['fixChoices']['applied'], 'structural'), 'hidden on Ready and Customize; the answer is kept');
        $this->assertSame(['kind:new', 'kind:new'], array_column($page['fixChoices']['applied'], 'to'));
    }

    public function test_the_archived_column_is_used_automatically_on_the_matching_step(): void
    {
        $table = new ImportTable('trello', ['Name', 'Archived'], [['Name' => 'Order seeds', 'Archived' => 'Yes']]);
        $page = $this->steps(
            integrations: ['resolveProviderFields' => ['Name', 'Archived']],
            presets: ['recognise' => ['id' => 'trello', 'archived' => ['Archived']], 'keyColumn' => null, 'refColumn' => null],
        )->matchingStep([], $this->provider(table: $table), $this->integration());

        $this->assertSame('Archived', $page['archivedColumn']);
    }

    public function test_lists_leantime_knows_are_not_a_question(): void
    {
        session(['currentImportEntity' => 'tickets']);

        $page = $this->steps(structure: ['lists' => ['To Do', 'Done'], 'listsKnown' => true, 'listChoice' => 'statuses'])
            ->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner'], $this->provider(), $this->integration());

        $this->assertSame(['ready', false, 'statuses', false], [$page['checkView'], $page['listsQuestion'], $page['epicsAndSprints']['lists'], $page['listsAsked']]);

        // Asked and answered, with nothing else to ask: Back on Ready asks it again.
        $page = $this->steps(structure: ['lists' => ['Spring'], 'listsKnown' => false, 'listChoice' => 'milestones'])
            ->checkStep(['importUpload' => 'upload-1', 'importTable' => 'v-Title,Owner', 'importLists' => 'milestones'], $this->provider(), $this->integration());
        $this->assertSame(['ready', true], [$page['checkView'], $page['listsAsked']]);
    }
}

/**
 * A provider with one upload ('upload-1') and the given table (null: the file is gone).
 */
class FakeImportProvider
{
    public function __construct(private readonly bool $currentUpload, private readonly ?ImportTable $table) {}

    public function isCurrentUpload(int $integrationId): bool
    {
        return $this->currentUpload;
    }

    public function currentUploadId(): ?string
    {
        return 'upload-1';
    }

    public function currentTable(): ?ImportTable
    {
        return $this->table;
    }

    public function tableVersion(?ImportTable $table = null): ?string
    {
        $table ??= $this->table;

        return $table === null ? null : 'v-'.implode(',', $table->headers);
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function geValues(): array
    {
        return $this->table->rows ?? [];
    }
}
