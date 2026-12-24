<?php

namespace Leantime\Domain\Install\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilderContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Leantime\Core\Configuration\AppSettings;

/**
 * SchemaBuilder provides database-agnostic table creation for Leantime installation.
 *
 * This class uses Laravel's Schema Builder to create all database tables,
 * supporting both MySQL and PostgreSQL. It replaces the raw SQL DDL statements
 * that were previously MySQL-specific.
 *
 * On MySQL and MariaDB, text() is TEXT and holds 64 KB; a longer value is cut off without an
 * error, because the connection does not use strict mode. Columns that hold what people write
 * (docs, boards, notes, descriptions, comments) or stored settings use mediumText(), 16 MB.
 * PostgreSQL uses its unlimited text type for both.
 */
class SchemaBuilder
{
    public function __construct(
        private readonly AppSettings $appSettings
    ) {}

    /**
     * Create all database tables for a fresh Leantime installation.
     *
     * @throws \Exception If table creation fails
     */
    public function createAllTables(): void
    {
        $this->createCalendarTable();
        $this->createCanvasTable();
        $this->createCanvasItemsTable();
        $this->createApprovalsTable();
        $this->createClientsTable();
        $this->createCommentTable();
        $this->createFileTable();
        $this->createGcallinksTable();
        $this->createNoteTable();
        $this->createProjectsTable();
        $this->createPunchClockTable();
        $this->createReadTable();
        $this->createRelationUserProjectTable();
        $this->createTicketHistoryTable();
        $this->createTicketsTable();
        $this->createGoalHistoryTable();
        $this->createTimesheetsTable();
        $this->createUserTable();
        $this->createSprintsTable();
        $this->createStatsTable();
        $this->createSettingsTable();
        $this->createAuditTable();
        $this->createQueueTable();
        $this->createPluginsTable();
        $this->createNotificationsTable();
        $this->createEntityRelationshipTable();
        $this->createIntegrationTable();
        $this->createReactionsTable();
        $this->createAccessTokensTable();
        $this->createJobsTable();
        $this->createRecurringPatternsTable();
        $this->createWorkStructureTables();
        $this->createRolesTable();
        $this->createPermissionsTable();
        $this->createRolePermissionsTable();
        $this->createOAuthTables();
    }

    /**
     * Insert initial data after tables are created.
     *
     * @param  array  $values  Installation form values containing company, email, firstname, lastname
     * @param  string  $pwReset  Password reset token
     */
    public function insertInitialData(array $values, string $pwReset): void
    {
        // Insert initial client/company
        DB::table('zp_clients')->insert([
            'id' => 1,
            'name' => $values['company'],
            'street' => '',
            'zip' => 0,
            'city' => '',
            'state' => '',
            'country' => '',
            'phone' => '',
            'internet' => '',
            'published' => null,
            'age' => null,
            'email' => '',
        ]);

        // Insert initial admin user (status 'i' = inactive, requires password reset)
        DB::table('zp_user')->insert([
            'id' => 1,
            'username' => $values['email'],
            'password' => '',
            'firstname' => $values['firstname'],
            'lastname' => $values['lastname'],
            'phone' => '',
            'profileId' => '',
            'lastlogin' => null,
            'lastpwd_change' => null,
            'status' => 'i',
            'expires' => null,
            'role' => '50',
            'session' => '',
            'sessiontime' => '',
            'wage' => 0,
            'hours' => 0,
            'description' => null,
            'clientId' => 0,
            'notifications' => 1,
            'createdOn' => now(),
            'pwReset' => $pwReset,
        ]);

        // Insert initial settings
        DB::table('zp_settings')->insert([
            ['key' => 'db-version', 'value' => $this->appSettings->dbVersion],
            ['key' => 'companysettings.telemetry.active', 'value' => 'true'],
            // New projects without a client go under the client created above (Company settings).
            ['key' => 'companysettings.defaultClientId', 'value' => '1'],
        ]);

        // zp_clients and zp_user are seeded with explicit id = 1 above. MySQL
        // auto-advances AUTO_INCREMENT after an explicit-id insert; Postgres
        // leaves the BIGSERIAL sequence at 1, so the next auto-id INSERT (e.g.
        // OIDC JIT user creation) collides on the primary key. Re-sync the
        // sequences to MAX(id) on Postgres. No-op on MySQL. (#3380)
        $this->resyncSequences(['zp_clients', 'zp_user']);
    }

    /**
     * Re-sync BIGSERIAL sequences to MAX(id) for tables seeded with explicit
     * ids. Postgres-only; a no-op on every other driver.
     *
     * @param  string[]  $tables  Tables whose `id` sequence should be advanced.
     */
    private function resyncSequences(array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($tables as $table) {
            DB::statement(
                "SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM {$table}), 1))",
                [$table]
            );
        }
    }

    /**
     * Create zp_calendar table.
     */
    private function createCalendarTable(): void
    {
        Schema::create('zp_calendar', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->dateTime('dateFrom')->nullable();
            $table->dateTime('dateTo')->nullable();
            $table->mediumText('description')->nullable();
            $table->string('kind', 255)->nullable();
            $table->string('allDay', 10)->nullable();

            $table->index(['userId', 'dateFrom', 'dateTo'], 'idx_calendar_userId_dateFrom_dateTo');
        });
    }

    /**
     * Create zp_canvas table.
     */
    private function createCanvasTable(): void
    {
        Schema::create('zp_canvas', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 255)->nullable();
            $table->integer('author')->nullable();
            $table->dateTime('created')->nullable();
            $table->integer('projectId')->nullable();
            $table->string('type', 45)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 50)->nullable()->default('ocean');
            $table->dateTime('modified')->nullable();

            $table->index(['projectId', 'type'], 'ProjectIdType');
            $table->index(['type', 'id'], 'idx_canvas_type_id');
        });
    }

    /**
     * Create zp_canvas_items table.
     */
    private function createCanvasItemsTable(): void
    {
        Schema::create('zp_canvas_items', function (Blueprint $table): void {
            $table->id();
            $table->mediumText('description')->nullable();
            $table->mediumText('assumptions')->nullable();
            $table->mediumText('data')->nullable();
            $table->mediumText('conclusion')->nullable();
            $table->text('why_this_matters')->nullable();
            $table->text('starting_picture')->nullable();
            $table->string('box', 255)->nullable();
            $table->integer('author')->nullable();
            $table->dateTime('created')->nullable();
            $table->dateTime('modified')->nullable();
            $table->integer('canvasId')->nullable();
            $table->integer('sortindex')->nullable();
            $table->string('status', 255)->nullable();
            $table->string('relates', 255)->nullable();
            $table->string('milestoneId', 255)->nullable();
            $table->string('title', 255)->nullable();
            $table->integer('parent')->nullable();
            $table->integer('featured')->nullable();
            $table->text('tags')->nullable();
            $table->integer('kpi')->nullable();
            $table->mediumText('data1')->nullable();
            $table->mediumText('data2')->nullable();
            $table->mediumText('data3')->nullable();
            $table->mediumText('data4')->nullable();
            $table->mediumText('data5')->nullable();
            $table->dateTime('startDate')->nullable();
            $table->dateTime('endDate')->nullable();
            $table->text('setting')->nullable();
            $table->string('metricType', 45)->nullable();
            $table->decimal('startValue', 10, 2)->nullable();
            $table->decimal('currentValue', 10, 2)->nullable();
            $table->decimal('endValue', 10, 2)->nullable();
            $table->integer('impact')->nullable();
            $table->integer('effort')->nullable();
            $table->integer('probability')->nullable();
            $table->text('action')->nullable();
            $table->integer('assignedTo')->nullable();

            $table->index(['canvasId', 'box'], 'CanvasLookUp');
            $table->index(['box', 'milestoneId'], 'idx_canvas_items_box_milestoneId');
            $table->index(['box', 'status', 'author'], 'idx_canvas_items_box_status_author');

            if ($this->supportsFullText()) {
                $table->fullText(['title', 'description', 'data', 'assumptions', 'conclusion', 'tags'], 'zp_canvas_items_search_ft');
            }
            $table->index(['parent', 'title'], 'idx_canvas_items_parent_title');
        });
    }

    /**
     * Create zp_approvals table.
     */
    private function createApprovalsTable(): void
    {
        Schema::create('zp_approvals', function (Blueprint $table): void {
            $table->id();
            $table->string('module', 100)->nullable();
            $table->integer('entityId')->nullable();
            $table->integer('requestorId')->nullable();
            $table->integer('approverId')->nullable();
            $table->integer('approvalStatus')->nullable();
            $table->dateTime('requestedOn')->nullable();
            $table->dateTime('lastStatusChange')->nullable();
        });
    }

    /**
     * Create zp_clients table.
     */
    private function createClientsTable(): void
    {
        Schema::create('zp_clients', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 200)->nullable();
            $table->string('street', 200)->nullable();
            $table->integer('zip')->nullable();
            $table->string('city', 50)->nullable();
            $table->string('state', 50)->nullable();
            $table->string('country', 50)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('internet', 200)->nullable();
            $table->integer('published')->nullable();
            $table->integer('age')->nullable();
            $table->string('email', 255)->nullable();
            $table->dateTime('modified')->nullable();
        });
    }

    /**
     * Create zp_comment table.
     */
    private function createCommentTable(): void
    {
        Schema::create('zp_comment', function (Blueprint $table): void {
            $table->id();
            $table->string('module', 200)->nullable();
            $table->integer('userId')->nullable();
            $table->integer('commentParent')->nullable();
            $table->dateTime('date')->nullable();
            $table->integer('moduleId')->nullable();
            $table->mediumText('text')->nullable();
            $table->string('status', 50)->nullable();

            $table->index(['moduleId', 'module', 'commentParent'], 'idx_comment_moduleId_module_commentParent');
            $table->index(['userId', 'module'], 'idx_comment_userId_module');
            $table->index(['moduleId', 'module', 'date'], 'idx_comment_moduleId_module_date');

            if ($this->supportsFullText()) {
                $table->fullText(['text'], 'zp_comment_search_ft');
            }
        });
    }

    /**
     * Create zp_file table.
     *
     * Note: MySQL uses ENUM for module, but for cross-database compatibility
     * we use a string column with application-level validation.
     */
    private function createFileTable(): void
    {
        Schema::create('zp_file', function (Blueprint $table): void {
            $table->id();
            // Using string instead of enum for PostgreSQL compatibility
            // Valid values: project, ticket, client, user, lead, export, private
            $table->string('module', 50)->nullable();
            $table->integer('moduleId')->nullable();
            $table->integer('userId')->nullable();
            $table->string('extension', 10)->nullable();
            $table->string('encName', 255)->nullable();
            $table->string('realName', 255)->nullable();
            $table->dateTime('date')->nullable();

            $table->index(['module', 'moduleId', 'userId'], 'idx_file_module_moduleId_userId');
        });
    }

    /**
     * Create zp_gcallinks table.
     */
    private function createGcallinksTable(): void
    {
        Schema::create('zp_gcallinks', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->mediumText('url')->nullable();
            $table->string('name', 255)->nullable();
            $table->string('colorClass', 100)->nullable();

            $table->index(['userId'], 'idx_gcallinks_userId');
        });
    }

    /**
     * Create zp_note table.
     */
    private function createNoteTable(): void
    {
        Schema::create('zp_note', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->string('title', 255)->nullable();
            $table->mediumText('description')->nullable();
        });
    }

    /**
     * Create zp_projects table.
     */
    private function createProjectsTable(): void
    {
        Schema::create('zp_projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->nullable();
            $table->integer('clientId')->nullable();
            $table->mediumText('details')->nullable();
            $table->integer('state')->nullable();
            $table->string('hourBudget', 255)->nullable()->default('');
            $table->integer('dollarBudget')->nullable();
            $table->integer('active')->nullable();
            $table->mediumText('menuType')->nullable();
            $table->mediumText('psettings')->nullable();
            $table->text('metadata')->nullable();
            $table->integer('parent')->nullable();
            $table->string('type', 45)->nullable();
            $table->dateTime('start')->nullable();
            $table->dateTime('end')->nullable();
            $table->dateTime('created')->nullable();
            $table->dateTime('modified')->nullable();
            $table->mediumText('avatar')->nullable();
            $table->mediumText('cover')->nullable();
            $table->integer('sortIndex')->nullable();
        });
    }

    /**
     * Create zp_punch_clock table.
     *
     * Note: Has a composite primary key (id, userId).
     */
    private function createPunchClockTable(): void
    {
        Schema::create('zp_punch_clock', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId');
            $table->integer('minutes')->nullable();
            $table->integer('hours')->nullable();
            $table->integer('punchIn')->nullable();

            $table->index(['userId'], 'idx_punch_clock_userId');
        });
    }

    /**
     * Create zp_read table.
     *
     * Note: MySQL uses ENUM for module, but for cross-database compatibility
     * we use a string column with application-level validation.
     */
    private function createReadTable(): void
    {
        Schema::create('zp_read', function (Blueprint $table): void {
            $table->id();
            // Using string instead of enum for PostgreSQL compatibility
            // Valid values: ticket, message
            $table->string('module', 50)->nullable();
            $table->integer('moduleId')->nullable();
            $table->integer('userId')->nullable();

            $table->index(['userId', 'module', 'moduleId'], 'idx_read_userId_module_moduleId');
        });
    }

    /**
     * Create zp_relationuserproject table (junction table for user-project relationships).
     */
    private function createRelationUserProjectTable(): void
    {
        Schema::create('zp_relationuserproject', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->integer('projectId')->nullable();
            $table->integer('wage')->nullable();
            $table->string('projectRole', 20)->nullable();

            $table->index(['projectId'], 'zp_relationuserproject_projectId_index');
            $table->index(['userId'], 'zp_relationuserproject_userId_index');
            $table->index(['userId', 'projectId'], 'idx_relationuserproject_userId_projectId');
        });
    }

    /**
     * Create zp_tickethistory table.
     */
    private function createTicketHistoryTable(): void
    {
        Schema::create('zp_tickethistory', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->integer('ticketId')->nullable();
            $table->string('changeType', 255)->nullable();
            $table->string('changeValue', 150)->nullable();
            $table->dateTime('dateModified')->nullable();

            $table->index(['ticketId'], 'idx_tickethistory_ticketId');
            // A to-do's changes in a period (status events, the closed to-dos rule). Upgraded
            // installs got it from an earlier migration; fresh installs didn't until now.
            $table->index(['ticketId', 'dateModified'], 'idx_tickethistory_ticketId_dateModified');
            // "Which to-dos did this person change the status of, and when" (the closed to-dos rule).
            $table->index(['userId', 'changeType', 'dateModified'], 'idx_tickethistory_userId_changeType_dateModified');
        });
    }

    /**
     * Create zp_goal_history table (append-only record of goal metric values over time).
     */
    private function createGoalHistoryTable(): void
    {
        Schema::create('zp_goal_history', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('itemId');
            $table->double('value')->nullable();
            $table->integer('userId')->nullable();
            $table->dateTime('dateRecorded')->nullable();

            $table->index(['itemId', 'dateRecorded'], 'idx_goal_history_item_date');
        });
    }

    /**
     * Create zp_tickets table.
     */
    private function createTicketsTable(): void
    {
        Schema::create('zp_tickets', function (Blueprint $table): void {
            $table->id();
            $table->integer('projectId')->nullable();
            $table->string('headline', 255)->nullable();
            $table->mediumText('description')->nullable();
            $table->mediumText('acceptanceCriteria')->nullable();
            $table->text('outcomeImpact')->nullable();
            $table->dateTime('date')->nullable();
            $table->dateTime('dateToFinish')->nullable();
            $table->string('priority', 60)->nullable();
            $table->integer('status')->nullable();
            $table->integer('userId')->nullable();
            $table->string('os', 30)->nullable();
            $table->string('browser', 30)->nullable();
            $table->string('resolution', 30)->nullable();
            $table->string('component', 100)->nullable();
            $table->string('version', 20)->nullable();
            $table->string('url', 100)->nullable();
            $table->integer('dependingTicketId')->nullable();
            $table->dateTime('editFrom')->nullable();
            $table->dateTime('editTo')->nullable();
            $table->string('editorId', 75)->nullable();
            $table->float('planHours')->nullable();
            $table->float('hourRemaining')->nullable();
            $table->string('type', 255)->nullable();
            $table->integer('production')->default(0);
            $table->integer('staging')->default(0);
            $table->float('storypoints')->nullable();
            $table->integer('sprint')->nullable();
            $table->bigInteger('sortindex')->nullable();
            $table->bigInteger('kanbanSortIndex')->nullable();
            $table->string('tags', 255)->nullable();
            $table->integer('milestoneid')->nullable();
            $table->integer('leancanvasitemid')->nullable();
            $table->integer('retrospectiveid')->nullable();
            $table->integer('ideaid')->nullable();
            $table->string('zp_ticketscol', 45)->nullable();
            $table->dateTime('modified')->nullable();

            $table->index(['projectId', 'userId'], 'ProjectUserId');
            $table->index(['status', 'sprint'], 'StatusSprint');
            $table->index(['sortindex'], 'Sorting');
            $table->index(['editorId'], 'idx_tickets_editorId');
            $table->index(['milestoneid'], 'idx_tickets_milestoneid');
            $table->index(['editFrom'], 'idx_tickets_editFrom');
            $table->index(['editTo'], 'idx_tickets_editTo');
            $table->index(['dateToFinish'], 'idx_tickets_dateToFinish');
            $table->index(['modified'], 'idx_tickets_modified');
            $table->index(['projectId', 'status'], 'idx_tickets_projectId_status');
            $table->index(['projectId', 'type'], 'idx_tickets_projectId_type');
            $table->index(['status', 'type'], 'idx_tickets_status_type');
            $table->index(['dependingTicketId'], 'idx_tickets_dependingTicketId');

            if ($this->supportsFullText()) {
                $table->fullText(['headline', 'description', 'tags'], 'zp_tickets_search_ft');
            }
        });
    }

    /**
     * Create zp_timesheets table.
     */
    private function createTimesheetsTable(): void
    {
        Schema::create('zp_timesheets', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->integer('ticketId')->nullable();
            $table->dateTime('workDate')->nullable();
            $table->float('hours')->nullable();
            $table->mediumText('description')->nullable();
            $table->string('kind', 175)->nullable();
            $table->integer('invoicedEmpl')->nullable();
            $table->integer('invoicedComp')->nullable();
            $table->dateTime('invoicedEmplDate')->nullable();
            $table->dateTime('invoicedCompDate')->nullable();
            $table->string('rate', 255)->nullable();
            $table->integer('paid')->nullable();
            $table->dateTime('paidDate')->nullable();
            $table->dateTime('modified')->nullable();

            $table->unique(['userId', 'ticketId', 'workDate', 'kind'], 'Unique');
            $table->index(['ticketId'], 'idx_timesheets_ticketId');
            $table->index(['userId', 'workDate'], 'idx_timesheets_userId_workDate');
            $table->index(['ticketId', 'workDate'], 'idx_timesheets_ticketId_workDate');
        });
    }

    /**
     * Create zp_user table.
     */
    private function createUserTable(): void
    {
        Schema::create('zp_user', function (Blueprint $table): void {
            $table->id();
            $table->string('username', 175);
            $table->string('password', 255)->nullable()->default('');
            $table->string('firstname', 100)->nullable()->default('');
            $table->string('lastname', 100)->nullable()->default('');
            $table->string('phone', 25)->nullable()->default('');
            $table->string('profileId', 100)->nullable()->default('');
            $table->dateTime('lastlogin')->nullable();
            $table->string('status', 1)->default('A');
            $table->dateTime('expires')->nullable();
            $table->string('role', 200);
            $table->string('session', 100)->nullable();
            $table->string('sessiontime', 50)->nullable();
            $table->integer('wage')->nullable();
            $table->integer('hours')->nullable();
            $table->integer('weekly_hours')->nullable();
            $table->string('employment_type', 20)->nullable();
            $table->mediumText('description')->nullable();
            $table->integer('clientId')->nullable();
            $table->integer('notifications')->nullable();
            $table->string('pwReset', 100)->nullable();
            $table->dateTime('pwResetExpiration')->nullable();
            $table->integer('pwResetCount')->nullable();
            $table->tinyInteger('forcePwReset')->nullable();
            $table->dateTime('lastpwd_change')->nullable();
            $table->mediumText('settings')->nullable();
            $table->tinyInteger('twoFAEnabled')->default(0);
            $table->string('twoFASecret', 200)->nullable();
            $table->dateTime('createdOn')->nullable();
            $table->string('source', 200)->nullable();
            $table->string('jobTitle', 200)->nullable();
            $table->string('jobLevel', 50)->nullable();
            $table->string('department', 200)->nullable();
            $table->dateTime('modified')->nullable();

            $table->unique(['username'], 'username');
            $table->index(['clientId'], 'idx_user_clientId');
        });
    }

    /**
     * Create zp_sprints table.
     */
    private function createSprintsTable(): void
    {
        Schema::create('zp_sprints', function (Blueprint $table): void {
            $table->id();
            $table->integer('projectId')->nullable();
            $table->string('name', 45)->nullable();
            $table->dateTime('startDate')->nullable();
            $table->dateTime('endDate')->nullable();
            $table->dateTime('modified')->nullable();

            $table->index(['projectId', 'startDate', 'endDate'], 'idx_sprints_projectId_startDate_endDate');
        });
    }

    /**
     * Create zp_stats table.
     *
     * Note: This table has no primary key, only indexes.
     */
    private function createStatsTable(): void
    {
        Schema::create('zp_stats', function (Blueprint $table): void {
            $table->integer('sprintId')->nullable();
            $table->integer('projectId')->nullable();
            $table->dateTime('date')->nullable();
            $table->integer('sum_todos')->nullable();
            $table->integer('sum_open_todos')->nullable();
            $table->integer('sum_progres_todos')->nullable();
            $table->integer('sum_closed_todos')->nullable();
            $table->float('sum_planned_hours')->nullable();
            $table->float('sum_estremaining_hours')->nullable();
            $table->float('sum_logged_hours')->nullable();
            $table->float('sum_points')->nullable();
            $table->float('sum_points_done')->nullable();
            $table->float('sum_points_progress')->nullable();
            $table->float('sum_points_open')->nullable();
            $table->integer('sum_todos_xs')->nullable();
            $table->integer('sum_todos_s')->nullable();
            $table->integer('sum_todos_m')->nullable();
            $table->integer('sum_todos_l')->nullable();
            $table->integer('sum_todos_xl')->nullable();
            $table->integer('sum_todos_xxl')->nullable();
            $table->integer('sum_todos_none')->nullable();
            $table->integer('tickets')->nullable();
            $table->float('daily_avg_hours_booked_todo')->nullable();
            $table->float('daily_avg_hours_booked_point')->nullable();
            $table->float('daily_avg_hours_planned_todo')->nullable();
            $table->float('daily_avg_hours_planned_point')->nullable();
            $table->float('daily_avg_hours_remaining_point')->nullable();
            $table->float('daily_avg_hours_remaining_todo')->nullable();
            $table->integer('sum_teammembers')->nullable();

            $table->index(['projectId', 'sprintId'], 'idx_stats_projectId');
            $table->index(['projectId', 'sprintId', 'date'], 'idx_stats_projectId_sprintId_date');
            $table->index(['sprintId', 'date'], 'idx_stats_sprintId_date');
        });
    }

    /**
     * Create zp_settings table (key-value store).
     */
    private function createSettingsTable(): void
    {
        Schema::create('zp_settings', function (Blueprint $table): void {
            $table->string('key', 175)->primary();
            $table->mediumText('value')->nullable();
        });
    }

    /**
     * Create the OAuth tables (Laravel Passport's schema with the zp_ prefix) used by MCP sign-in.
     * Shared by fresh installs and update_sql_30535, and safe to call again: existing tables are
     * left alone.
     *
     * auth_codes/access_tokens.password_fingerprint tie each code and token to the password the user
     * had when it was approved/issued (see Core\Auth\OAuth\OAuthTokenStore). clients.first_authorized_at
     * marks clients a user approved at least once; only the others are purged as unused.
     *
     * @param  SchemaBuilderContract|null  $schema  Schema builder of the connection to migrate; the default connection when null.
     */
    public function createOAuthTables(?SchemaBuilderContract $schema = null): void
    {
        $schema ??= Schema::getFacadeRoot();

        if (! $schema->hasTable('zp_oauth_clients')) {
            $schema->create('zp_oauth_clients', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->nullableMorphs('owner');
                $table->string('name');
                $table->string('secret')->nullable();
                $table->string('provider')->nullable();
                $table->text('redirect_uris');
                $table->text('grant_types');
                $table->boolean('revoked');
                $table->dateTime('first_authorized_at')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('zp_oauth_auth_codes')) {
            $schema->create('zp_oauth_auth_codes', function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->unsignedBigInteger('user_id')->index();
                $table->uuid('client_id');
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->string('password_fingerprint', 64)->nullable();
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! $schema->hasTable('zp_oauth_access_tokens')) {
            $schema->create('zp_oauth_access_tokens', function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->uuid('client_id')->index();
                $table->string('name')->nullable();
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->string('password_fingerprint', 64)->nullable();
                $table->timestamps();
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! $schema->hasTable('zp_oauth_refresh_tokens')) {
            $schema->create('zp_oauth_refresh_tokens', function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->char('access_token_id', 80)->index();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
        }
    }

    /**
     * Create zp_roles table — the DB-backed role definitions for the native
     * permission engine. Ships the six built-in roles (seeded separately) and is
     * extensible with custom roles. `level` preserves the legacy "at least"
     * hierarchy (5..50); `isSystem` flags the built-ins as protected. `roleKey` is the
     * value stored in zp_user.role (built-ins 5..50, custom roles 100+); `baseRole` is the
     * built-in role a custom role acts as for checks by role name.
     */
    private function createRolesTable(): void
    {
        Schema::create('zp_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('displayName', 100)->nullable();
            $table->integer('roleKey')->nullable();
            $table->integer('level');
            $table->string('baseRole', 50)->nullable();
            $table->tinyInteger('isSystem')->default(0);
            $table->text('description')->nullable();
            $table->dateTime('createdOn')->nullable();
            $table->dateTime('modified')->nullable();

            $table->unique(['name'], 'idx_roles_name');
            $table->unique(['roleKey'], 'idx_roles_roleKey');
            $table->index(['level'], 'idx_roles_level');
        });
    }

    /**
     * Create zp_permissions table — the `domain.action` vocabulary, synced from each
     * domain's ProvidesPermissions declarations by `permissions:sync`. `isProjectScoped`
     * marks capabilities evaluated against a project's role vs company-wide.
     */
    private function createPermissionsTable(): void
    {
        Schema::create('zp_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('permissionKey', 150);
            $table->string('domain', 60);
            $table->string('action', 100);
            $table->string('label', 191)->nullable();
            $table->tinyInteger('isProjectScoped')->default(1);
            $table->dateTime('createdOn')->nullable();
            $table->dateTime('modified')->nullable();

            $table->unique(['permissionKey'], 'idx_permissions_key');
            $table->index(['domain'], 'idx_permissions_domain');
        });
    }

    /**
     * Create zp_role_permissions table — the many-to-many grant map linking roles to
     * the permissions they hold. Edited by an administrator (future role-management UI).
     */
    private function createRolePermissionsTable(): void
    {
        Schema::create('zp_role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('roleId');
            $table->unsignedBigInteger('permissionId');

            $table->unique(['roleId', 'permissionId'], 'idx_role_permissions_unique');
            $table->index(['roleId'], 'idx_role_permissions_roleId');
            $table->index(['permissionId'], 'idx_role_permissions_permissionId');
        });
    }

    /**
     * Create zp_audit table.
     */
    private function createAuditTable(): void
    {
        Schema::create('zp_audit', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->integer('projectId')->nullable();
            $table->string('action', 45)->nullable();
            $table->string('entity', 45)->nullable();
            $table->integer('entityId')->nullable();
            $table->text('values')->nullable();
            $table->dateTime('date')->nullable();

            $table->index(['projectId'], 'idx_audit_projectId');
            $table->index(['projectId', 'action'], 'idx_audit_projectAction');
            $table->index(['projectId', 'entity', 'entityId'], 'idx_audit_projectEntityEntityId');
        });
    }

    /**
     * Create zp_queue table (message queue).
     */
    private function createQueueTable(): void
    {
        Schema::create('zp_queue', function (Blueprint $table): void {
            $table->string('msghash', 50)->primary();
            $table->string('channel', 255)->nullable();
            $table->integer('userId');
            $table->string('subject', 255)->nullable();
            $table->text('message');
            $table->dateTime('thedate');
            $table->integer('projectId');
            // The entity an email is about, in the inbox's terms (zp_notifications.module /
            // moduleId), so the digest can tell already-read items from new ones.
            $table->string('module', 45)->nullable();
            $table->integer('moduleId')->nullable();
            // The digest's wording for the row (JSON): see EmailWorker.
            $table->text('summary')->nullable();

            $table->index(['projectId'], 'idx_queue_projectId');
            $table->index(['userId'], 'idx_queue_userId');
            // Serves the batch read: one channel, oldest first, msghash breaking ties, LIMIT n.
            $table->index(['channel', 'thedate', 'msghash'], 'idx_queue_channel_thedate_msghash');
        });
    }

    /**
     * Create zp_plugins table.
     */
    private function createPluginsTable(): void
    {
        Schema::create('zp_plugins', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 45)->nullable();
            $table->tinyInteger('enabled')->nullable();
            $table->string('description', 255)->nullable();
            $table->string('version', 45)->nullable();
            $table->dateTime('installdate')->nullable();
            $table->string('foldername', 45)->nullable();
            $table->string('homepage', 255)->nullable();
            $table->string('authors', 255)->nullable();
            $table->text('license')->nullable();
            $table->string('format', 45)->nullable();
            $table->string('activatedInstallId', 255)->nullable();
        });
    }

    /**
     * Create zp_notifications table.
     */
    private function createNotificationsTable(): void
    {
        Schema::create('zp_notifications', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId');
            $table->integer('read')->nullable();
            $table->string('type', 45)->nullable();
            $table->string('module', 45)->nullable();
            $table->integer('moduleId')->nullable();
            $table->dateTime('datetime')->nullable();
            $table->string('url', 255)->nullable();
            $table->integer('authorId')->nullable();
            $table->text('message')->nullable();

            $table->index(['userId'], 'idx_notifications_userId');
            $table->index(['userId', 'datetime'], 'idx_notifications_userId_datetime');
            $table->index(['userId', 'read'], 'idx_notifications_userId_read');
        });
    }

    /**
     * Create zp_entity_relationship table (polymorphic relationships).
     */
    private function createEntityRelationshipTable(): void
    {
        Schema::create('zp_entity_relationship', function (Blueprint $table): void {
            $table->id();
            $table->integer('entityA')->nullable();
            $table->string('entityAType', 45)->nullable();
            $table->integer('entityB')->nullable();
            $table->string('entityBType', 45)->nullable();
            $table->string('relationship', 45)->nullable();
            $table->dateTime('createdOn')->nullable();
            $table->integer('createdBy')->nullable();
            $table->text('meta')->nullable();

            $table->index(['entityA', 'entityAType', 'relationship'], 'idx_entity_relationship_entityA');
            $table->index(['entityB', 'entityBType', 'relationship'], 'idx_entity_relationship_entityB');
        });
    }

    /**
     * Create zp_integration table.
     */
    private function createIntegrationTable(): void
    {
        Schema::create('zp_integration', function (Blueprint $table): void {
            $table->id();
            $table->string('providerId', 45)->nullable();
            $table->string('method', 45)->nullable();
            $table->string('entity', 45)->nullable();
            $table->text('fields')->nullable();
            $table->string('schedule', 45)->nullable();
            $table->string('notes', 45)->nullable();
            $table->text('auth')->nullable();
            $table->string('meta', 45)->nullable();
            $table->dateTime('createdOn')->nullable();
            $table->integer('createdBy')->nullable();
            $table->string('lastSync', 45)->nullable();
        });
    }

    /**
     * Create zp_reactions table (emoji reactions).
     */
    private function createReactionsTable(): void
    {
        Schema::create('zp_reactions', function (Blueprint $table): void {
            $table->id();
            $table->integer('userId')->nullable();
            $table->integer('moduleId')->nullable();
            $table->string('module', 45)->nullable();
            $table->string('reaction', 45)->nullable();
            $table->dateTime('date')->nullable();

            $table->index(['moduleId', 'module', 'reaction'], 'idx_reactions_entity');
            $table->index(['userId', 'moduleId', 'module', 'reaction'], 'idx_reactions_user');
        });
    }

    /**
     * Create zp_access_tokens table (Laravel Sanctum personal access tokens).
     *
     * Public because update_sql_30504() reuses it to self-heal installs that
     * reached that migration without the table (see #3706). Keeping one
     * definition here also keeps the create database-agnostic, unlike the raw
     * MySQL in update_sql_30400().
     */
    public function createAccessTokensTable(): void
    {
        Schema::create('zp_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type', 255);
            $table->unsignedBigInteger('tokenable_id');
            $table->string('name', 255);
            $table->string('token', 64);
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            // Push notification registration (see update_sql_30504, which adds the same
            // columns to upgraded installs). A fresh install never runs that migration, so
            // without these it can't store a device token and mobile push never arrives.
            $table->string('push_token', 255)->nullable();
            $table->string('push_platform', 16)->nullable();
            $table->string('push_provider', 8)->nullable();
            $table->timestamp('push_token_updated_at')->nullable();
            $table->timestamp('push_invalidated_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['token'], 'personal_access_tokens_token_unique');
            $table->index(['tokenable_type', 'tokenable_id'], 'personal_access_tokens_tokenable_type_tokenable_id_index');
            $table->index(['tokenable_id', 'push_invalidated_at'], 'idx_access_tokens_tokenable_push');
        });
    }

    /**
     * Create zp_jobs table (Laravel job queue).
     */
    private function createJobsTable(): void
    {
        Schema::create('zp_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue', 255);
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');

            $table->index(['queue'], 'zp_jobs_queue_index');
        });
    }

    /**
     * Create zp_recurring_patterns table.
     */
    private function createRecurringPatternsTable(): void
    {
        Schema::create('zp_recurring_patterns', function (Blueprint $table): void {
            $table->id();
            $table->integer('entityId');
            $table->string('module', 50);
            $table->string('type', 50);
            $table->string('trigger', 50);
            $table->integer('interval')->default(1);
            $table->text('weekDays')->nullable();
            $table->integer('monthDay')->nullable();
            $table->text('months')->nullable();
            $table->string('action', 20)->default('reset');
            $table->dateTime('lastProcessed')->nullable();
            $table->dateTime('nextProcessingDate')->nullable();
            $table->tinyInteger('enabled')->default(1);

            $table->index(['entityId'], 'idx_recurring_patterns_entityId');
        });
    }

    /**
     * Create the WorkStructure tables: structure definitions, their element
     * types, intra-structure relationships, and cross-structure mappings.
     */
    private function createWorkStructureTables(): void
    {
        Schema::create('zp_work_structures', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->string('type', 50)->default('custom');
            $table->integer('created_by')->nullable();
            $table->json('meta')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('modified_at')->nullable();

            $table->unique(['title'], 'idx_work_structures_title');
            $table->index(['type'], 'idx_work_structures_type');
        });

        Schema::create('zp_work_structure_elements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('structure_id');
            $table->string('type_key', 50);
            $table->string('label', 100);
            $table->text('description')->nullable();
            $table->string('domain_reference', 255)->nullable();
            $table->integer('sort_order')->default(0);
            $table->json('meta')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['structure_id'], 'idx_wse_structure_id');
            $table->unique(['structure_id', 'type_key'], 'idx_wse_structure_type_key');
        });

        Schema::create('zp_work_structure_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('structure_id');
            $table->unsignedBigInteger('from_element_id');
            $table->unsignedBigInteger('to_element_id');
            $table->string('relationship_type', 50);
            $table->text('description')->nullable();
            $table->json('meta')->nullable();

            $table->index(['structure_id'], 'idx_wsr_structure_id');
        });

        Schema::create('zp_work_structure_mappings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_structure_id');
            $table->unsignedBigInteger('source_element_id');
            $table->unsignedBigInteger('target_structure_id');
            $table->unsignedBigInteger('target_element_id');
            $table->string('mapping_type', 50)->default('generates');
            $table->json('meta')->nullable();

            $table->index(['source_structure_id', 'target_structure_id'], 'idx_wsm_source_target');
            // Enforce the same idempotency key StructureRegistry::registerMappings()
            // checks in application code, so a race can't insert a duplicate mapping
            // for the same source element → target structure.
            $table->unique(['source_structure_id', 'source_element_id', 'target_structure_id'], 'idx_wsm_unique_mapping');
        });
    }

    /**
     * Full-text indexes (global search) exist on MySQL/MariaDB only; see Install::update_sql_30529().
     */
    private function supportsFullText(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
