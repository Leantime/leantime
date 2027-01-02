# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## About Leantime

Leantime is an open source project management system designed for non-project managers. It combines strategy, planning, and execution in an easy-to-use interface. The application is built with PHP (Laravel), MySQL, and a JS frontend. Current version: 3.6.2.

## Current State & Active Migrations

These are ongoing architectural efforts. None need to be fixed proactively -- they provide context for understanding why the codebase has mixed patterns.

### 1. HTMX Migration (In Progress)
**Goal**: Replace jQuery AJAX and full-page reloads with HTMX partial updates.
**Status**: 8 of 42 domains have dedicated `Hxcontrollers/` with 19 total HxControllers. ~57 Blade templates and ~14 tpl.php files use HTMX attributes.
**Domains with HxControllers**: Tickets, Projects, Timesheets, Widgets, Menu, Notifications, Plugins, Help.
**Pattern**: Main page controllers load minimal data + skeleton; content loads via HTMX partials. New async work should use HTMX, not jQuery AJAX.

### 2. Template Migration (In Progress)
**Goal**: Move from legacy `.tpl.php` to Laravel Blade `.blade.php`.
**Status**: ~198 `.tpl.php` files (legacy) vs ~91 `.blade.php` files in domains + ~33 in shared Views. About 30% migrated.
- **Fully modernized (Blade-only)**: Dashboard, Gamecenter, Goalcanvas, Menu, Notifications, Plugins, Widgets
- **Partially modernized (mix)**: Auth, Calendar, Comments, Help, Projects, Tickets, Timesheets, Users
- **Fully legacy (TPL-only)**: Blueprints/Canvas, Clients, Files, Ideas, Wiki, Sprints, Setting, etc.
**Pattern**: Main page views tend to stay `.tpl.php` while new partials and HTMX fragments use `.blade.php`. When touching templates, prefer Blade for new work.

### 3. Service Layer / JSON-RPC
**Current state**: Services are the business logic layer AND the JSON-RPC API surface. Any public method on a service class can be called via `leantime.rpc.{domain}.{service}.{method}`. The `@api` annotation marks intended API methods but is NOT enforced at runtime.

### 4. Plugin System (Private Submodule)
**Current state**: `app/Plugins/` is a git submodule pointing to a private repository for commercial plugins. In the OSS repo this directory is essentially empty. Three plugin types: system (env config, loads at boot), custom (folder), marketplace (phar + license key).

### 5. Event System (String-Based, Moving to Class-Based)
**Current state**: 100% string-based event names dynamically generated from class namespace (e.g., `leantime.domain.tickets.services.tickets.updateTicket.ticket_updated`). Only one class-based event exists: `Files/Events/FileUploaded.php` (boilerplate). The `DispatchesEvents` trait is mixed into nearly every core class. Future work should prefer class-based events where practical.

### 6. JavaScript Architecture (Outdated, Needs Componentization)
**Current state**: All JS uses a global `leantime` namespace with IIFE module pattern. ~7-8MB of JS loaded on every page (no code splitting). jQuery 3.7.1 + Bootstrap 2.x (ancient) still in use. The editor is Tiptap 2 (TinyMCE is gone). Both Moment.js and Luxon included (redundant). A file-based per-domain loading system was planned but remains commented out in `webpack.mix.js`. Eventually needs componentized architecture with code splitting.

## Development Environment Setup

### Requirements
- PHP 8.2+
- MySQL 8.0+ or MariaDB 10.6+
- Required PHP extensions: BC Math, Ctype, cURL, DOM, Exif, Fileinfo, Filter, GD, Hash, LDAP, Multibyte String, MySQL, OPcache, OpenSSL, PCNTL, PCRE, PDO, Phar, Session, Tokenizer, Zip, SimpleXML

### Local Development with Docker (Recommended)
```bash
# First build the development environment
make clean build

# Start the development server
make run-dev
```

This starts the containers in `.dev/docker-compose.yaml`:
- Leantime app: http://localhost:5080 (https: 5443)
- MySQL 8.4 (`leantime-db`; database, user and password `leantime`), MailDev (web UI on container port 8081), Redis and S3Ninja. These publish random host ports: `docker compose --file .dev/docker-compose.yaml port maildev 8081` shows MailDev's. There is no phpMyAdmin.
- The test compose file (`make unit-test` / `make acceptance-test`) serves Leantime on port 8002.

### Manual Local Development
```bash
# Install dependencies
make install-deps-dev

# Build for development
make build-dev

# Point your web server to the public/ directory
# Create MySQL database
# Copy config/sample.env to config/.env and configure your database
# Navigate to <localdomain>/install
```

## Common Commands

### Build Commands
```bash
make install-deps-dev    # Install development dependencies
make install-deps        # Install production dependencies
make build-dev           # Build for development (with source maps)
make build               # Build for production
make clear-cache         # Clear cache
make package             # Package for release
npx mix                  # Build js/css using webpack (run in root or within a plugin)
```

### Testing Commands
```bash
make phpstan             # Run static analysis (level 0)
make test-code-style     # Run code style checks (Laravel Pint)
make fix-code-style      # Fix code style issues (Laravel Pint)
make unit-test           # Run unit tests (Docker)
make acceptance-test     # Run acceptance tests (Docker)

# Run specific acceptance test groups (inside Docker):
docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run -g api --steps
docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run -g timesheet --steps
# Available groups: api, timesheet, login, ticket, user
```

### CLI Commands
Leantime extended the standard Laravel artisan command and includes several command-line tools located in the `app/Command` directory that can be executed via:
```bash
php bin/leantime [command]
```

Common commands:
- `system:update` - Update the Leantime installation
- `plugin:enable [pluginname]` - Enable a specific plugin
- `plugin:disable [pluginname]` - Disable a specific plugin
- `plugin:install [pluginname]` - Install a plugin from the marketplace
- `plugin:list` - List all installed plugins
- `user:add` - Add a new user
- `setting:save [key] [value]` - Save a system setting

## Code Architecture

### Directory Structure

- `app/` - Main application code
  - `Core/` - Framework core components
    - `Application/` - Application service providers
    - `Auth/` - Authentication services (guards, Sanctum tokens)
    - `Bootstrap/` - Custom bootstrap (LoadConfig)
    - `Configuration/` - App configuration (Environment, DefaultConfig, AppSettings, laravelConfig)
    - `Console/` - Console kernel
    - `Controller/` - Base controllers (Controller, HtmxController, Frontcontroller, Composer)
    - `Db/` - Database abstraction (Db, Repository, DbColumn, DatabaseHelper)
    - `Domains/` - Base domain interfaces (DomainService, DomainRepository, DomainModel)
    - `Events/` - Event system (EventDispatcher, DispatchesEvents trait)
    - `Exceptions/` - Exception handling
    - `Files/` - File management
    - `Http/` - HTTP handling (HttpKernel, IncomingRequest, ApiRequest, HtmxRequest)
    - `Middleware/` - Request middleware (16 middlewares)
    - `Plugins/` - Plugin infrastructure
    - `Routing/` - Route loading
    - `Support/` - Helper utilities (CarbonMacros, DateTimeHelper, Format, Cast)
    - `UI/` - Template handling (Template, Theme, ViewsServiceProvider)
  - `Domain/` - Application domains (~42 modules, after the canvas-variant consolidation into Blueprints), organized by feature
    - Each domain typically contains:
      - `Controllers/` - HTTP endpoints
      - `Hxcontrollers/` - HTMX-specific controllers
      - `Repositories/` - Data access
      - `Services/` - Business logic
      - `Models/` - Data structures
      - `Templates/` - View templates (`.tpl.php`, `.blade.php`, `partials/`)
      - `Js/` - Domain-specific JavaScript
      - `Composers/` - View composers
      - `Listeners/` - Event listeners
      - `Htmx/` - HTMX event enums
      - `Middleware/` - Domain middleware
      - `register.php` - Event/filter listener registration
  - `Views/` - Shared view files
    - `Templates/layouts/` - Layout skeletons (app, entry, blank, error, registration)
    - `Templates/components/` - Shared Blade components (`<x-global::componentName>`)
    - `Templates/sections/` - Header, footer, nav sections
    - `Composers/` - Shared view composers (App, Header, Footer, Entry, PageBottom)
  - `Plugins/` - Extension plugins (git submodule to private repo)
  - `Language/` - Internationalization files (INI-based)
- `bootstrap/` - Application bootstrap files
- `config/` - Configuration files (.env, sample.env)
- `public/` - Web root directory
  - `assets/` - Static assets (CSS, JS, images, fonts)
  - `dist/` - Built/compiled assets (output of `npx mix`)
  - `theme/` - Theme files (default, minimal)
- `storage/` - Storage for logs, cache, and sessions
- `tests/` - Test files (Codeception v5.1)
  - `Acceptance/` - Acceptance tests (Cest format, WebDriver + Selenium)
  - `Unit/` - Unit tests (extending Laravel TestCase)

### General Architecture Overview
The application is built on Laravel 12 with significant custom components. It uses a plugin system for extensibility.
Leantime follows a domain-driven architecture:

**Core**

Framework code (Laravel) and any extended classes are in the `app/Core` folder.
Core manages all shared functionality and base features.

**Domain**

~42 domain modules in `app/Domain/`. Each module has several layers representing one domain:

1. **Controllers** handle HTTP requests and delegate to services
2. **Services** contain business logic and orchestrate operations
3. **Repositories** access and manipulate data storage
4. **Models** represent data structures
5. **Templates** represent view files (Blade and legacy PHP)
6. **Listeners** contain event listeners
7. **Jobs** are queueing jobs

**Plugins**
Plugins are installable domain modules living in `app/Plugins/`.
Each plugin follows the same structure as domain modules but also contains a `composer.json` file for plugin identification.
Plugins can be managed as folders or pre-packaged phar files.

### Domain Module Reference

**Core Feature Domains**: Tickets, Projects, Users, Sprints, Timesheets, Calendar, Comments, Files, Wiki, Ideas, Reports, Notifications, Dashboard, Widgets, Menu, Tags, Reactions, Entityrelations, Audit, Read

**Canvas Domains**: The ~14 individual canvas-variant domains (Cpcanvas, Dbmcanvas, Leancanvas, Swotcanvas, etc.) were **consolidated into a single `Blueprints` domain**. The variants no longer exist as separate domains — they are YAML-defined and selected by slug at runtime. Remaining canvas-family domains:
- **Blueprints** — the consolidated canvas framework and current base. Native routes `/blueprints/{canvasSlug}/...` ({canvasSlug} = swot/lean/goal/etc.); legacy `/{x}canvas/...` paths 301-redirect here. All canvas data lives in the shared `zp_canvas` (boards, `type` column) + `zp_canvas_items` (items, `box` column) tables, keyed by `canvasId`. `Wiki` and `Goalcanvas` both `extend Blueprints`; the old `Canvas` repo `extends BlueprintsRepository`.
- **Goalcanvas** — extends Blueprints; fully Blade with its own service.
- **Logicmodelcanvas** — newer canvas type; still routed through the legacy `Canvas` controllers (Frontcontroller).
- **Canvas** — the *old* base, now semi-legacy/dead. Only `Logicmodelcanvas` still rides on its controllers; otherwise a deprecated shim layer over Blueprints. New canvas work should target Blueprints, never the old `Canvas` domain.

**System Domains**: Api, Auth, Cron, CsvImport, Connector, Environment, Errors, Install, Ldap, Modulemanager, Oidc, Plugins, Queue, Setting, TwoFA

**Backend-only Domains** (no UI): Audit, Entityrelations, Ldap, Reactions, Read, Tags, Queue

**Shared canvas tables (IDOR caution)**: `zp_canvas` and `zp_canvas_items` are shared across **every** canvas type with one id sequence. A bare-id repository read/write can therefore land on a *foreign* canvas type or project. Canvas-family service/repo methods must fail **closed** — resolve the entity's real project (returning false/null/0 when the id doesn't match the expected `type`/`box`) and authorize against that, never falling back to `session('currentProject')`. (See Wiki/Ideas for the established pattern.)

### Architecture Details

#### Application Boot Sequence

1. `public/index.php` loads helpers, autoloader, creates Application via `bootstrap/app.php`
2. `bootstrap/app.php` creates `Leantime\Core\Application` (extends Laravel's), binds HttpKernel, ConsoleKernel, ExceptionHandler, IncomingRequest
3. `Bootloader::getInstance()->boot($app)` captures request and routes to HttpKernel or ConsoleKernel
4. **HttpKernel bootstrappers** (in order): LoadEnvironmentVariables, **LoadConfig** (custom -- loads `laravelConfig.php` + Environment), HandleExceptions, RegisterFacades, RegisterProviders, BootProviders
5. **Middleware pipeline** processes the request (see Middleware section)
6. **Routing**: Tries Laravel routes first, falls back to Frontcontroller if no match

#### Config

System Administrators can configure Leantime using .env files or Environment variables. These need to be stored in the `config/` folder.

**Custom config loader** (`app/Core/Bootstrap/LoadConfig.php`):
- Creates `Environment` instance as config repository (NOT Laravel's standard Repository)
- Loads from `app/Core/Configuration/laravelConfig.php` (NOT from `config/` PHP files)
- Priority order: Environment Variables > .env file > PHP config file > DefaultConfig defaults
- Maps `#[LaravelConfig('dotted.key')]` attributes on `DefaultConfig` properties to Laravel config

**Important**: The list of ServiceProviders is stored in `laravelConfig.php`. ALL Laravel config (database, cache, session, auth, etc.) lives in this single file, not in separate `config/*.php` files. Standard `artisan publish` will NOT work correctly.

User-editable variables should be added to `config/sample.env` and exposed via `LEAN_*` prefix.

#### Data Layer Architecture (To Be Refactored)

1. **Repository Classes**: Located in domain-specific `/Repositories` folders, these classes extend `Leantime\Core\Db\Repository` and provide the data access layer. They mix raw SQL queries with Laravel Query Builder depending on when code was written. The `dbcall()` method provides a wrapper that dispatches events around SQL execution.

2. **Models**: Located in domain-specific `/Models` folders, these are simple data structures with public properties. No ORM annotations, no validation, no encapsulation. Properties typically use `mixed` type hints. Some use `#[DbColumn('name')]` attributes for column mapping.

3. **Database Abstraction**: `Core/Db/Db.php` wraps Laravel's `DatabaseManager` (not raw PDO anymore). `Core/Db/DatabaseHelper.php` provides cross-database compatibility helpers for MySQL, PostgreSQL, and MS SQL Server.

4. **Table Naming Convention**: Database tables use a `zp_` prefix (e.g., `zp_projects`, `zp_users`).

The following areas will need refactoring for Doctrine integration:

- **Repository Pattern**: Current repositories mix domain logic with data access. They need to be refactored to use Doctrine's EntityManager.
- **Entity Definition**: Current models need to be converted to proper Doctrine entities with annotations/attributes for mapping.
- **SQL Statements**: Raw SQL queries need to be replaced with Doctrine's DQL or QueryBuilder.
- **Column Attributes**: The current `DbColumn` attribute will need to be replaced with Doctrine's mapping annotations.
- **Transactions**: Current manual transaction handling would be replaced with Doctrine's transaction management.
- **Relationship Management**: Current manual relationship handling would be replaced with Doctrine's relationship mappings.

#### HTTP Layer Architecture

**Dual Routing System**:
1. **Laravel Routes** (new, preferred): Standard `routes.php` files in domains and plugins, loaded by `RouteLoader`
2. **Frontcontroller** (legacy, deprecated but still handles most requests): Convention-based URL-to-class mapping

**Frontcontroller URL Convention** (`Core/Controller/Frontcontroller.php`):
```
/module/action           -> Domain\{Module}\Controllers\{Action}::get()|post()
/module/action/id        -> Domain\{Module}\Controllers\{Action}::get()|post() with id param
/module/action/id/method -> Domain\{Module}\Controllers\{Action}::method()
/hx/module/action        -> Domain\{Module}\Hxcontrollers\{Action}
```
Resolution order: Domain Controllers > Domain Hxcontrollers > Plugin Controllers > Plugin Hxcontrollers

**Two Controller Method Patterns** (both coexist):
1. **`run()` method (legacy, ~55 controllers)**: Single method handles GET and POST with inline `$_POST`/`$_GET` checks
2. **`get($params)` / `post($params)` (modern, ~83 controllers)**: Separate methods per HTTP verb. Returns `Response`. **Prefer this pattern for new code.**

**Request Types** (auto-detected via `RequestTypeDetector`):
- `IncomingRequest` - Standard web requests
- `ApiRequest` - API requests (adds `getAuthorizationHeader()`, `getAPIKey()`, `getBearerToken()`)
- `HtmxRequest` - HTMX requests (adds `isBoosted()`, `getTarget()`, `getTriggerName()`, etc.)

**Middleware Stack** (exact order in `HttpKernel.php`):
1. `TrustProxies` - Proxy trust validation
2. `StartSession` - Session init with locking and exponential backoff
3. `Installed` - Redirects to `/install` if not installed
4. `Updated` - Redirects to update if DB version behind
5. `LoadPlugins` - Fires events that trigger user plugin `register.php` loading
6. `InitialHeaders` - Security headers (CSP, X-Frame-Options) -- filterable by plugins
7. `AuthCheck` - Authentication (web guards + API guards, 2FA check, public route bypass)
8. `AuthenticateSession` - Password hash validation, Leantime user session data
9. `RequestRateLimiter` - Rate limits (per minute; keyed by IP + session user id; API/MCP/general share a counter): login 20/min, API 120/min, MCP 300/min, general 2000/min — overridable via `LEAN_RATELIMIT_*`
10. `HandleCors` - CORS handling
11. `ValidatePostSize` - POST size validation
12. `TrimStrings` - Whitespace trimming (except passwords)
13. `ConvertEmptyStringsToNull` - Empty string to null
14. `SetCacheHeaders` - Cache control with etag support
15. `Localization` - Language, timezone, date/time formats, CarbonImmutable macros
16. `CurrentProject` (domain middleware) - Sets active project context for non-HTMX/API requests

**Two-Pipeline Architecture**: After the core middleware stack, a second pipeline runs for plugin-registered middleware:
```php
// Core middleware -> Plugin middleware -> Router dispatch
```
Plugins register into this second pipeline via `Registration::registerMiddleware()`.

#### Event System

Leantime has a custom event system in `Core/Events/` that implements Laravel's `Dispatcher` interface but provides two parallel mechanisms (similar to WordPress hooks):

**Events** (fire-and-forget):
```php
self::dispatch_event('ticket_created', $payload);
```

**Filters** (modify data through a pipeline):
```php
$result = self::dispatch_filter('beforeReturnAllPlugins', $installedPlugins, ['enabledOnly' => $enabledOnly]);
```

**Event Name Convention**: Names are auto-generated from class namespace + method:
```
leantime.domain.tickets.services.tickets.updateTicket.ticket_updated
```
Moving a class changes all its event names -- this is why class-based events are the desired direction.

**Listener Registration** (in `register.php` files):
```php
// Class-based listener (calls handle() method)
EventDispatcher::add_event_listener(
    'leantime.domain.projects.services.projects.notifyProjectUsers.notifyProjectUsers',
    NotifyProjectUsers::class
);

// Closure listener with wildcard
EventDispatcher::addEventListener('leantime.domain.auth.*.userSignUpSuccess', function ($params) {
    $helperService = app()->make(\Leantime\Domain\Help\Services\Helper::class);
    $helperService->createDefaultProject(session('userdata.id'), session('userdata.role'));
});

// Filter listener with priority
EventDispatcher::add_filter_listener(
    'leantime.domain.menu.repositories.menu.getMenuStructure.menuStructures.project',
    function ($menu) { $menu['newItem'] = [...]; return $menu; },
    50  // lower = earlier execution
);
```

**Pattern Matching**: Supports `*` (any string), `?` (any char), `{RGX:pattern:RGX}` (inline regex).

**Blade Directives**: `@dispatchEvent('eventName')`, `@dispatchFilter('filterName', $data)`

**Event Discovery** (`discoverListeners()`): Called at boot, scans all `app/Domain/*/register.php` files + system plugin `register.php` files. User-enabled plugin register files load later via `LoadPlugins` middleware event.

**register.php Pattern Guide**: Domains that have `register.php`: Auth, CsvImport, Help, Install, Notifications, Plugins, Queue, Reports. These files:
- Register event/filter listeners via `EventDispatcher`
- Schedule cron jobs via Laravel Scheduler
- Hook into application lifecycle events
- All currently use string-based event names

#### Service Layer Architecture

The service layer implements business logic and follows these principles:

1. **Domain Services**: Located in domain-specific `/Services` folders, these classes implement the `Leantime\Core\Domains\DomainService` interface.

2. **Responsibility**: Service classes encapsulate business rules and coordinate between repositories, often combining data from multiple repositories.

3. **Implementation Pattern**:
   - Services delegate data access to repositories
   - Services handle domain-specific validation rules
   - Services trigger events when important state changes occur
   - Services implement permission checks and authorization logic
   - Use constructor-based DI with PHP 8 promoted properties
   - Use `DispatchesEvents` trait for event integration
   - Use `dispatch_filter()` for plugin hook points

4. **Filter System**: Services use a filter system to allow plugins to modify data before and after processing.

5. **API Exposure**: Most public methods in service classes are marked with `@api` annotation to indicate they are part of the stable API. Any public service method can be called via JSON-RPC at `leantime.rpc.{Domain}.{Service}.{method}` -- the `@api` annotation is documentation only, not enforced at runtime.

When refactoring for Doctrine:
- Services will need to work with Doctrine entities instead of array structures
- Transaction handling would be moved from repositories to services
- Hydration logic can be simplified using Doctrine's entity manager

#### JSONRPC API Architecture

Leantime provides its users with a JSON-RPC 2.0 API. The API is a thin wrapper accessible through the API domain (`app/Domain/Api/Controllers/Jsonrpc.php`) and provides structured access to the service layers of all domains.

**Method routing convention**:
```
leantime.rpc.{domain}.{methodname}                  # 4 segments (service = domain name)
leantime.rpc.{domain}.{servicename}.{methodname}     # 5 segments
```

**How it works**: The controller uses PHP Reflection to introspect service method parameters, matches request params by name, validates required params, and attempts type casting. Services are resolved via `app()->make()`.

**Authentication**: Two types:
1. **Leantime API Keys** (`x-api-key` header): Format `lt_{user}_{key}`, acts as service account
2. **Laravel Sanctum** (Bearer tokens): Personal access tokens, created by each user in core (My Profile → Personal Access Tokens, `Auth/Hxcontrollers/PersonalTokens.php`)

**Deprecated API controllers**: The `app/Domain/Api/Controllers/` directory contains legacy REST-like controllers (Tickets.php, Projects.php, etc.) that return JSON. These are deprecated -- all new JS API calls should go through the JSON-RPC endpoint.

#### Template System

Leantime uses a dual template system actively migrating from PHP to Blade:

**Template types**:
- `.tpl.php` (~198 files) - Legacy PHP templates using `$tpl->get('variable')` pattern
- `.blade.php` (~91 in domains, ~33 in Views) - Modern Laravel Blade
- `.sub.php` (~19 files) - Reusable legacy template fragments via `$tpl->displaySubmodule()`
- `.inc.php` (~10 files) - Canvas base includes

**Shared View Folder** (`app/Views/`):
- `Templates/layouts/` - Layout skeletons: `app.blade.php` (main), `entry.blade.php` (login), `blank.blade.php`, `error.blade.php`, `registration.blade.php`
- `Templates/components/` - Shared Blade components: accordion, badge, button, dropdownPill, inlineLinks, inlineSelect, loader, loadingText, pageheader, selectable, tabs, undrawSvg, plus kanban sub-components
- `Templates/sections/` - header, footer, pageBottom, appAnnouncement
- `Composers/` - App, Header, Footer, Entry, PageBottom

**Component syntax**: `<x-global::componentName>` for shared, `<x-widgets::moveableWidget>` for domain-specific. Anonymous components resolve automatically — `<x-{domain}::{name}>` → `app/Domain/{Domain}/Templates/components/{name}.blade.php`, `<x-global::{name}>` → `app/Views/Templates/components/{name}.blade.php` (registered in `ViewsServiceProvider::registerBladeCompiler()`).

**Three component types** (prefer components over `@include`'d partials for anything reusable):
1. **Presentational (anonymous)** — pure markup driven by `@props`, no controller. Lives in `Templates/components/`, called `<x-{domain}::{name}>`. The default for cards/badges/submenus/etc.
2. **HTMX-backed** — a self-fetching/refreshing widget backed by an `HxController` (`init()` DI, `$view`, action methods). Mounted with the standard `<x-global::hx>` component instead of hand-written `hx-get`/`hx-trigger` boilerplate. Declare the event contract on an `HxComponent` (see below).
3. **Class-backed** — a Blade component with a PHP class for constructor DI / computed props. Class at `app/Domain/{Domain}/View/Components/{Name}.php` (or `app/Views/Components/` for global), resolves before the anonymous file. Use sparingly, only when logic is too heavy for an anonymous component and it is not a server fetch.

`partials/` is reserved for non-reusable, page-specific fragments and for `HxController` `$view` targets.

**Template rendering methods** (on `Template` class):
- `display($template, $layout, $code)` - Full page render with layout
- `displayPartial($template)` - Render without layout
- `displayFragment($viewPath, $fragment)` - HTMX fragment rendering
- `displaySubmodule($alias)` - Render legacy submodule
- `emptyResponse()` - Empty HTTP response

**HTMX for asynchronous calls**

Leantime is using HTMX for elements that should update asynchronously. The process is ongoing.
The goal is that the main page controllers are loading minimal amounts of data to show the page and some shared components (think filters or similar) and all content is being loaded via htmx.
All htmx controllers are inside the HxControllers folder. Templates for htmx calls should be in `templates/partials` as they only represent a small part of the page content.
If a partial or htmx call represents an entity that may be used in various other places (ticket cards, project cards, user cards etc) a component should be created.

**HTMX Pattern Guide**:

URL convention: `/hx/{module}/{controller}/{action}`

Creating an HxController:
```php
namespace Leantime\Domain\{Module}\Hxcontrollers;

use Leantime\Core\Controller\HtmxController;

class MyController extends HtmxController
{
    // Required: points to a Blade partial
    protected static string $view = '{module}::partials.myPartial';

    // DI via init(), NOT __construct()
    public function init(MyService $service): void
    {
        $this->service = $service;
    }

    // Action methods are named semantically, not by HTTP verb
    public function get($params): void
    {
        $this->tpl->assign('data', $this->service->getData($params['id']));
    }

    public function save(): void
    {
        $this->service->save($_POST);                        // dispatches TicketUpdated → HX-Trigger lt:tickets:ticket.updated
        $this->tpl->setNotification('Saved!', 'success');   // already emits HtmxUiEvents::Notify
    }
}
```

**Client (HTMX) event naming convention** — events travel server→browser on the `HX-Trigger` header. Two planes, kept separate from the backend `leantime.*` events:
- **Data events** (`lt:{domain}:{entity}.{verb}`, past tense): "entity X changed → refresh". Consumed declaratively via `hx-trigger="lt:tickets:ticket.updated from:body"`. Declared on the backend domain event class itself (see below): one class per fact, no separate client enum.
- **UI command events** (`lt:ui:{command}`): "do a UI thing" (toast, close modal). Backed by the single core enum `Leantime\Core\Events\Htmx\HtmxUiEvents` (Notify, ModalClose, …) — consumed by JS listeners in `app.js`/`modals.js`. Plugins reuse these, never mint their own `lt:ui:*`.

**Data events come from domain events** (the `ShouldBroadcast` idea, delivered over `HX-Trigger`). A class-based domain event that implements `EmitsClientEvent` declares its wire name in a `CLIENT_EVENT` constant. When it is dispatched during an **htmx request**, `EventDispatcher` queues the name (plus `#{id}` when `clientScope()` returns one) on the response via `HtmxEvents::queueFor()`. JSON-RPC, MCP, full page loads and queue jobs never get the header. Controllers don't emit data events by hand. `EventVocabularyTest` enforces the `lt:{domain}:{entity}.{verb}` format.

**Self-refresh rule** (`app.js`, `htmx:confirm`): a component doesn't refetch on a data event that its own request caused (the request's element sits inside it), because that response already rendered the change. Other components on the page still refresh. That is why emitting from the service is safe for widgets with inline edits. A control whose response doesn't render everything it affects opts back in with `data-lt-refresh-container` (e.g. the to-do widget's due-date picker, where the task has to move to its new date group). Only `lt:{domain}:{entity}.{verb}(#id)` events are affected, never `lt:ui:*` or client-only events like `lt:chip:changed`. The same handler also skips the refetch (for any event) when the response that carries the event is about to replace the component with an `outerHTML` swap: starting a timer on a to-do redraws `#timerHeadMenu`, so the header timer doesn't ask for itself as well. A control that redraws a component which can also refresh itself needs `hx-sync="#component:replace"`, and the component's own triggers need `queue:none`, so neither a refresh on its way nor a waiting one can take the component off the page first.

**The page updates without reloading** (`core/modals.js`, `core/pagePlace.js`; for plugins too). After a dialog saved something, the page behind it gets its new content in place. `leantime.modals.softReload()` does the same from a script. Don't call `location.reload()`: it loses the scroll position, open sections and typed text. The person's place is kept: scroll, tab, sections, the cursor, and text in other forms that isn't saved yet.

- `<form method="post" data-lt-save-in-place>`: a form on a page saves the same way. Only for forms whose save comes back to the same page.
- `lt:ui:page.refreshed` (on `document`): new content is on the page. `detail.element` is the element whose content is new, `detail.page` the page document it came from (read parts outside the content from it, e.g. a count in the header). Page scripts inside the content ran again already. Scripts loaded once, like a plugin's bundle, set their part up here. It can fire many times, so setting up twice must do no harm.
- `lt:ui:page.refreshing` (before the request): add request headers to `detail.headers`. A page made of parts that load on their own can refresh just those: `event.preventDefault()` and a promise in `detail.ownRefresh` (My Work does, `Widgetcontroller.js`). `lt:ui:page.refreshed` follows when it resolves. Check `event.cancelable`: a form that saves in place needs the whole answer.
- One part swapped by htmx doesn't send `lt:ui:page.refreshed`: `htmx.onLoad` gets the new element. A plugin that sets up its own markup needs both:

```js
var setUp = function (root) {
    root.querySelectorAll('.my-plugin-list:not([data-ready])').forEach(function (list) {
        list.setAttribute('data-ready', '');
        // … make it sortable, add a picker, …
    });
};
htmx.onLoad(setUp);                                          // a part htmx swapped in, and the first load
document.addEventListener('lt:ui:page.refreshed', function (event) {
    setUp(event.detail.element || document);                 // content refreshed after a save
});
```

UI commands stay an enum: `HtmxUiEvents` implements `HtmxEvent` via `InteractsWithHtmxEvents` (`event()`→wire value, `scoped($id)`, `trigger()`). PHP enums can't implement `__toString`, so use `event()`/`->value` in PHP; Blade `{{ Events::Case }}` renders the value via Laravel's `e()`. `$this->tpl->emit(...)` / `$this->setHTMXEvent(...)` accept an `HtmxEvent` case, an `EmitsClientEvent` class name or a raw string (all resolved by `HtmxEvents::name()`).

```php
// app/Domain/Tickets/Events/TicketUpdated.php
final class TicketUpdated implements EmitsClientEvent, LeantimeEvent {
    use InteractsWithClientEvents, InteractsWithEvents;

    public const CLIENT_EVENT = 'lt:tickets:ticket.updated';

    public function __construct(public readonly ?int $ticketId = null) {}

    // also emits "lt:tickets:ticket.updated#42" for components mounted for one ticket
    public function clientScope(): ?int { return $this->ticketId; }
}

// The service dispatches it; the htmx response carries it. Nothing to emit in the controller.
TicketUpdated::dispatch(ticketId: $id);
```

Plugins reference the event class with `::class` (`setHTMXEvent(TicketUpdated::class)`, `htmxEvent: TicketUpdated::class`). `::class` compiles to a plain string without loading the class, so it never crashes. Core resolves it to the wire name in `HtmxEvents::name()`. Where a plugin needs the wire string itself, it calls `HtmxEvents::name(TicketUpdated::class)` and declares the core version that has it in `extra.leantime.requires`. Avoid `TicketUpdated::CLIENT_EVENT` in plugins: it fatals on a core without the constant, and system plugins skip the version guard.

**HTMX-backed components** — declare the event contract on an `HxComponent` and mount with `<x-global::hx>` (no hand-written boilerplate). The mount reads `listensTo()` so the emit side and the listen side reference the SAME event class and cannot drift apart:
```php
class Subtasks extends \Leantime\Core\Controller\HxComponent {
    protected static string $view = 'tickets::partials.subtasks';
    public static string $swap = 'innerHTML';
    public static function route(): string { return 'tickets/subtasks'; }
    public static function listensTo(): array { return [SubtasksUpdated::class]; }
    public static function emits(): array { return [SubtasksUpdated::class]; }
}
```
```blade
{{-- contract-driven: route + refresh triggers derived from the class --}}
<x-global::hx :for="\Leantime\Domain\Tickets\Hxcontrollers\Subtasks::class" :id="$ticket->id" trigger="load" />

{{-- attribute-driven escape hatch (one-offs / plugins) --}}
<x-global::hx endpoint="comments/reactions/get" :listen="[TicketUpdated::class]" />
```

Common HTMX patterns used:
- Lazy loading: `hx-trigger="revealed"` (widgets load when scrolled into view) — `<x-global::hx>` defaults to this
- Cross-component updates: `hx-trigger="lt:tickets:ticket.updated from:body"`
- Loading indicators: `hx-indicator=".htmx-indicator"` with `<x-global::loadingText>`
- Preloading: `preload="mouseover"` (hover-preload for dropdowns)
- Notifications: `$tpl->setNotification(...)` emits `HtmxUiEvents::Notify` (`lt:ui:notify`) → jQuery growl via the global listener in `app.js`

**Batch template variable assignment** (common pattern in HxControllers):
```php
array_map([$this->tpl, 'assign'], array_keys($tplVars), array_values($tplVars));
```

#### Role Management, Authorization and Authentication
- Leantime uses a combination of Laravel's standard Authentication and Sanctum and Custom auth providers.
- Three auth guards: `leantime` (web, session-based), `sanctum` (token), `jsonRpc` (API)
- Each user can have a role which is currently hard coded
- Each user can be assigned to 1 client
- Users can be assigned to projects
- Roles give users access to data or parts of the system
- Additionally each user has specific project access.
  - Projects can be either "Accessible to everyone", "accessible only by users within a client" or accessible by users directly assigned to the project only.
  - Admins and Owners can access all projects

**API Authentication**

System admins and users can create API Keys. There are 2 types of keys:
1. Leantime API Keys which act as service accounts and are handled like a regular user. Format: `lt_{user}_{key}`. The username is the api key name and password is the api-secret
2. Personal Access Tokens can be created by any user in core (My Profile → Personal Access Tokens); no plugin is needed. Tokens authenticate the user owning them. We use Laravel Sanctum for this.

**Additional Auth providers**
Leantime supports LDAP and OIDC authentication natively but can also integrate additional providers via Laravel Socialite (Authentik, Auth0, Gitea, GitHub, GitLab, Google, Keycloak, Microsoft, Okta, PropelAuth, EduID, SAML2).
These additional providers are switched on by the AdvancedAuth plugin. Signing in from the Leantime mobile app also needs AdvancedAuth: `Oidc/Controllers/Mobile.php` returns 404 without it.

#### Project Modules (per-project feature switches)
Admins switch features on or off per project (Project settings → Modules). It is a blanket switch, not role-based: off means off for everyone in that project, and no role can grant past it. Content is never deleted.
- **Infra in Core** (`app/Core/Modules`): `ModuleRegistry` (the switchable modules), `ProjectModules` (state per project), `Middleware/ProjectModuleGate` (blocks pages + `/hx` fragments of switched-off modules, after `CurrentProject`), the `@module('id', $projectId)` Blade condition, and a hook in `PermissionService::currentUserCan` (denies project-scoped permissions of the module's `permissionDomain` in that project, which covers JSON-RPC/MCP).
- **UI/API in Domain** (`app/Domain/Modulemanager`): the settings tab, the `getProjectModules`/`saveProjectModules` `@api` methods, the "not available" page, and `register.php`, which registers the core modules (Goals, Ideas, Blueprints, Docs, Files library, Reports, Time tracking). To-Dos, Milestones, the dashboard and comments are always on.
- **Storage**: `zp_projects.metadata` JSON, `{"modules": {"wiki": false}}`, holding only choices that differ from a module's default. Copied by `duplicateProject()`.
- **Plugins**: `$registration->registerModule([...])` in `register.php`. Menu items carry `module` (set automatically by `addMenuItem()`); a menu item whose `module` is off is hidden in project menus.
- A module's `permissionDomain` stays null when that domain also guards things that must keep working: `files.*` backs ticket attachments and editor uploads (so Files claims only the library route `files.browse`; `files/showAll` is the to-do attachment list), and `blueprints.*` backs every canvas type (Logic Model, whiteboards).
- **Global-permission domains** (Timesheets) can't use the permission hook, since their permissions carry no project. The service enforces the switch itself: `Timesheets::authorizeTicketForTimeEntry()` refuses to book time on a switched-off project's tickets, and the ticket screens wrap the timer and time tab in `@module('timesheets', $ticket->projectId)`. Existing entries stay readable, deletable and invoiceable.
- Cross-project reads that services serve in-process (MCP tools, polling) filter rows with `ProjectModules::withoutSwitchedOffProjects()`, which bulk-loads the switches in one query.
- The old per-project `menuType` column is retired: core no longer reads or writes it. It stays in the schema until the plugins that still select it are updated.

#### Side Apps (right-hand rail + panel)
An icon rail on the right edge of every screen that uses the main layout; clicking an icon opens that app in a panel between the page content and the rail (one app at a time). No apps registered → no rail.
- **Infra in Core** (`app/Core/UI/SideApps`): `SideApp` (id, title, icon, `endpoint`, order, `permission`, `refreshOn`, `href`, `visibleWhen`) and `SideAppRegistry`. The `App` view composer passes the apps the user may see to `sections/sideApps.blade.php`; behaviour is `public/assets/js/app/core/sideApps.js`, styles `css/components/side-apps.css`.
- **Registering**: core domains in their `register.php` (`app()->make(SideAppRegistry::class)->register(new SideApp(...))`, see `Domain/Calendar/register.php`); plugins with `$registration->registerSideApp(['endpoint' => 'myplugin/sideApp/get', ...])`.
- **An app is an htmx fragment** (an `HxController` + partial) rendered at `/hx/{endpoint}`. `refreshOn` lists the client events (event classes or raw names) that re-fetch it while open. Its action carries its own `#[RequiresPermission]`: the registry's `permission` and `visibleWhen` only hide the icon. `icon` takes Font Awesome classes or an image path.
- **State**: open app (`sideApps.open`) and panel width (`sideApps.width`) are per-user `UiState` rows; the layout renders the panel open server-side. Phones start closed on every page and don't save open/close.
- **The panel is rebuilt on every full page load** (it survives dialog soft reloads). An app must restore itself each time it renders, from the server or `localStorage`; it can't keep state in memory across pages. An app's script must not rely on page globals or page-wide selectors: it shares the page with whatever screen is showing.
- **Layout**: rail and panel are sticky columns of the shell row (`.mainwrapper > .overlay`: left menu | `.rightpanel` content | panel | rail); the window stays the scroll container. Below 768px the open panel takes the content's place.

## Frontend Architecture

### Build System
Laravel Mix 6.x (Webpack 5.x) -- configured in `webpack.mix.js`. Output goes to `public/dist/` with version-stamped filenames.

**JS bundles** (ALL loaded on every page via `header.blade.php`):
- `compiled-htmx` + `compiled-htmx-extensions` - HTMX core + head-support, preload, SSE extensions
- `compiled-frameworks` - jQuery 3.7.1 + Bootstrap 2.x
- `compiled-framework-plugins` - jQuery UI, Chosen.js, growl, tags input, nestedSortable
- `compiled-global-component` - Luxon, Moment, Tippy.js, Uppy, Croppie, Packery, Shepherd.js, Isotope, GridStack, jsTree, Mermaid, Marked
- `compiled-tiptap-editor` + `compiled-tiptap-toolbar` - Tiptap 2 editor (`public/assets/js/app/core/tiptap/`). Plugins add toolbar buttons and slash commands via `leantime.tiptapController.registerToolbarButton()` / `registerSlashCommand()`
- `compiled-calendar-component` - FullCalendar + iCal.js
- `compiled-table-component` - DataTables + plugins
- `compiled-gantt-component` - Snap.svg + custom Frappe Gantt
- `compiled-chart-component` - Chart.js + Luxon adapter
- `compiled-app` - Core app + ALL domain JS files via glob `./app/Domain/**/*.js`

### JavaScript Architecture
**Global namespace**: All JS uses `leantime` namespace with IIFE module pattern:
```javascript
leantime.ticketsController = (function () {
    function doSomething() { ... }
    return { doSomething: doSomething };
})();
```

**Domain JS files** (46 total in `app/Domain/*/Js/`): Pattern mirrors backend -- `{domain}Repository.js` for AJAX, `{domain}Service.js` for logic, `{domain}Controller.js` for UI/DOM.

**Guidance**: Use HTMX for data loading/updates. Use JS only for interactivity (editors, drag-and-drop, etc.). Use JSON-RPC endpoint when fetch is needed. When using fetch:
```javascript
fetch(url, { credentials: "include", headers: { 'X-Requested-With': 'XMLHttpRequest' } })
```

### CSS Architecture
**Three-layer system**:
1. **Third-party**: Bootstrap 2.x, jQuery UI, Font Awesome 6.5.2, library-specific CSS
2. **Custom components**: `public/assets/css/components/` -- structure.css, style.default.css, nav.css, kanban.css, forms.css, mobile.css, tables.css, etc.
3. **Tailwind 3.4.x**: Available with `tw-` prefix to avoid Bootstrap conflicts. Only `@tailwind components` and `@tailwind utilities` active (base disabled). Moving towards Tailwind for new CSS.

**CSS Variables (Design Tokens)**: The theme system is built on 100+ CSS custom properties. Always use these instead of hardcoded values:
- Colors: `--accent1`, `--accent2`, `--primary-color`, `--primary-font-color`, `--primary-background`, `--secondary-background`, `--layered-background`
- Typography: `--primary-font-family`, `--base-font-size`, `--font-size-xs` through `--font-size-xxxl`
- Layout: `--box-radius`, `--box-radius-small`, `--box-radius-large`, `--element-radius`, `--input-radius`
- Shadows: `--min-shadow`, `--regular-shadow`, `--large-shadow`, `--input-shadow`
- Z-index: `--zlayer-1` through `--zlayer-9`
- Glass: `--glass-blur`, `--glass-background`, `--glass-border`

**Links are not underlined**, also not on hover. Don't add `text-decoration: underline` or `tw-underline` to a link.

### Theme System
Themes in `public/theme/{name}/` with `theme.ini`, `css/light.css`, `css/dark.css`.
Two built-in themes: **default** ("More") and **minimal** ("Less"), both with light/dark mode.
Fonts: Roboto (default), Atkinson Hyperlegible (accessibility), Shantell Sans.

## Pull Requests

PRs merge without a person once CI is green, Copilot's latest review is on the head commit and
every review thread is resolved. The rules Copilot reviews against are
`.github/copilot-instructions.md` and `.github/instructions/*.instructions.md`. Read them before
writing code in an area, not only before review.

**Before you build**
- **Decide first.** A new domain, a new table or column, a new setting, a changed `@api` contract,
  a change to who may do what, a new mechanism every caller has to adopt, or a new composer or npm
  dependency is a product decision. Ask Marcel first and write the answer under "Decisions" in the
  PR description. Review is not the place to discover these.
  - No new tables unless there is no other way. First look for an existing table that already holds
    this kind of thing. If you still think you need one, say what you tried and why it doesn't fit,
    and ask before writing code.
  - A new view, tab, filter, column, grouping or total on a page that already works is a product
    decision too. Ask Gloria first. The Project Hub stays simple: it's where a person finds and
    opens their own projects.
  - A page that nothing links to may be hidden on purpose. Ask Gloria before linking to it, fixing it
    or adding to it.
- **Look for related work.** Search open PRs and PRs merged in the last 30 days that touch the same
  files or feature (`gh pr list --state all --search "<feature words>"`), and say in the
  description how this PR relates. Don't build a second version of something already in review.
- **Use what exists.** Before writing a helper, component, CSS rule or JS module, search for one
  (`COMPONENTS.md`, Carbon macros, `dtHelper()`, `#[RequiresPermission]`, the Setting service).
- **No new components** unless there is no other way. A variant of one we have is fine. Say which one
  you looked at first.
- **Swap hand-made controls.** When you change part of a template that still has hand-made controls,
  swap those for our components in the same PR. Only in the part you're changing. Lower the number in
  the raw markup baseline (`tests/Unit/app/Views/Components/fixtures/raw-markup-baseline.json`), or say
  why it has to stay.
- **Two ways to do the same thing** follow the same steps. This keeps things that exist working the
  same. It's never a reason to add something to a place that doesn't have it.
- **UTC first.** Save and calculate in UTC. Turn it into the person's time zone only when showing it,
  and back to UTC right when they enter it.

**Shaping the PR**
- **Size.** At most 500 changed lines of production code (not counting `tests/`, language files,
  `public/dist/`, lockfiles). Over 500, the description says why. Over 1,000 needs Marcel's
  `size-exception` label. Split by what can land on its own. (A CI check will enforce this; until
  it lands, the `pr-self-review` agent counts.)
- **No PRs based on other PRs.** Copilot reviews only PRs whose base is `master`. A follow-up that
  needs an unmerged PR branches from it but targets `master` as a **draft** (drafts get no review);
  once the first PR merges, merge master into it and mark it ready. No sibling branches that
  contain each other's commits.
- **Schema.** Fresh installs never run `update_sql_*`: they build tables with `SchemaBuilder`
  (`createAllTables()`) and seed with `insertInitialData()` and `PermissionSeeder`. Every schema or
  seed change goes into both paths. Register the update in `$dbUpdates` and bump
  `AppSettings::$dbVersion`. `Install::sqlPrep()` is dead code; don't edit it.
- **Claim the migration number.** Put `Migration: NNNNN` in the PR description and check no open
  PR holds it: `gh pr list --search "\"Migration: NNNNN\" in:body"`.
- **Description.** Start every PR with what happened to the person, in one or two sentences: "After you
  install Leantime, the first setup page showed 'The installation was successful' above the form. The
  page already says where you are, so the message is gone." If it changes something people see, these
  parts come next. If nothing changes on screen, say that in one line instead.
  - **See it:** screenshots in the order it happens, one plain sentence above each. Before and after
    for a fix. For whoever makes the screenshots: use made-up names. Never write that in the PR.
  - **Where:** the page or window where people see it.
  - **Who:** who can use it, and who can't.
  - **How does it work?** The steps in plain words, one line each.
  - **How it's built:** which way you chose, what you decided against, and what to watch out for.
- **Words people see.** In a PR, a to-do, a comment or a message, use the word from the screen, never
  the code name. If the code name is needed, put it in brackets after it.
  - Before writing a page's name, open the page and read its title. As a page title, "My Projects" is
    only on two pages that nothing links to. Everyone else sees "Project Hub".
  - Say where a thing is the way a person gets there: "Timesheets, List View, click an entry".

  | On the screen | In the code |
  |---|---|
  | to-do | ticket |
  | Effort, on a to-do | `storypoints` |
  | Due, on a to-do | `dateToFinish` |
  | Assigned to, on a to-do | `editorId` |
  | Type, on a time entry | `kind` |
  | Logged Hours | `bookedHours` |
  | Project Hub | `projects/showMy`, `projectHub` |
  | program | a project with type `program` |
  | board | canvas |
  | Docs | `wiki` |
  | Retrospectives | `retroscanvas` |
  | Integrations | `connector` |
- **Docs.** A change people see (a label, what a role may do, a `LEAN_*` variable, an install or
  upgrade step, an `@api` method) names the docs.leantime.io page to update, or says "No docs
  change".
- **Plugins.** A plugins PR that needs this core PR names it and merges after it.

**Review**
- **Self-review before opening.** Run the `pr-self-review` agent with the branch, base and intent;
  fix what it finds, and write the one-line reason for anything you leave.
- **Three Copilot rounds, no more.** Copilot reviews a PR when it opens or leaves draft; it does
  not re-review on push. Round 1 is that review. Fix all of its threads in one batch, push, then
  request round 2 (GraphQL `requestReviewsByLogin` with
  `botLogins: ["copilot-pull-request-reviewer"]`; `gh pr edit --add-reviewer` does not work for
  Copilot). If round 2 is not clean, fix and request round 3. After round 3, fix only real defects
  this PR introduced, answer every thread, and hand the PR to Marcel; never request a fourth.
  Replying to threads needs no review, but every push does: the gate needs Copilot's latest review
  on the head commit. So push fixes and their tests together in one batch. A review that says
  Copilot could not complete it (billing) or couldn't run its full review (timeout banner) is not
  a round: request it again.
- **How could it happen?** Before fixing something a review found, ask how it could happen.
  - By using the app: fix it.
  - Only through a wrong API call: don't work around it where the data is read or shown. If it
    matters, refuse it where it's saved, with a clear message, in its own PR. Otherwise answer the
    comment in one sentence and move on.
  - Always fix it if it could show, change or delete someone else's data, get past a permission, or
    lose data.
  - Don't ask for another review round only because of such a comment.
- **Review threads.** Fix, reply on the thread, resolve it (GraphQL `resolveReviewThread`).
  - A finding the code or a passing test contradicts: reply with the evidence and resolve it.
  - A judgment call you decline: reply with the reason, leave it open, and list it under
    "Decisions" in the description for Marcel.
  - Read the newest Copilot review body too; it sometimes lists issues outside threads.
- **Description matches the diff.** Update it when the code changes.

**Git, for Claude sessions**
- Fetch and fast-forward before committing to a PR branch: Marcel may have merged master into it.
  Never force-push over someone else's commits.
- Worktrees of one checkout share `git stash`: don't stash in a shared worktree; use a WIP commit.

## Coding Guidelines

### Task Approach Hierarchy

When handling user requests, follow this priority order:

1. **Simple Queries**: For straightforward questions about existing code, use Read/Grep tools directly
2. **Code Modifications**: For changes to existing functionality, analyze the current implementation first
3. **New Features**: For new functionality, research similar existing patterns before implementing
4. **Debugging**: For bug fixes, reproduce the issue first, then implement the fix
5. **Complex Tasks**: For multi-step operations, use TodoWrite to plan before executing

### Context Management

#### Working with Large Codebases
- Use search tools (Grep, Glob) strategically to find relevant code before reading files
- When multiple files might be relevant, batch tool calls to read them efficiently
- Focus on understanding the specific area of code related to the user's request

#### Clarifying Requirements
- Ask clarifying questions when the user's request is ambiguous
- When multiple implementation approaches are possible, present options to the user
- If unsure about existing patterns or conventions, research the codebase first

#### Efficient Tool Usage
- Use Task tool for complex searches that might require multiple rounds
- Batch independent tool calls in single responses
- Read related files together when working on connected functionality

### Testing Strategy

**Framework**: Codeception v5.1 (wraps PHPUnit). All test targets are Docker-first via `make` commands.

#### When to Run Tests
- **Before making changes**: Run relevant tests to establish baseline
- **During development**: Run unit tests for the specific domain being modified
- **After implementation**: Run full test suite for the affected areas
- **Before committing**: Always run code style checks and static analysis

#### Test Selection Guidelines
- For API changes: Run API-specific acceptance tests (`-g api`)
- For domain-specific changes: Run tests for that domain (e.g., `-g timesheet`)
- For core changes: Run full test suite
- For frontend changes: Test both functionality and styling

#### Test Failure Handling
- Never ignore test failures
- Fix failing tests before proceeding with new functionality
- If tests are legitimately outdated, update them as part of the task

### Security Guidelines

#### Data Protection
- Never log sensitive user data (passwords, API keys, personal information)
- Use proper input validation and sanitization for all user inputs
- Follow the existing authentication and authorization patterns
- Be mindful of SQL injection prevention when working with database queries

#### Plugin Development Security
- When working with plugins, ensure they follow the same security standards
- Validate plugin inputs and outputs
- Don't expose internal system information through plugin APIs
- Follow the principle of least privilege for plugin permissions

#### Code Security Practices
- Use parameterized queries through the existing Repository pattern
- Validate file uploads and handle them securely
- Ensure proper session management
- Follow OWASP guidelines for web application security

### Performance Guidelines

#### Database Operations
- Use the existing Repository pattern instead of direct queries
- Be mindful of N+1 query problems when working with related data
- Consider database indexes when adding new query patterns
- Use pagination for large result sets

#### File Operations
- Use batch tool calls when reading multiple related files
- Avoid reading large files unnecessarily - use targeted searches first
- Consider memory usage when processing large datasets

#### Frontend Performance
- Minimize JavaScript bundle size when adding new features
- Use HTMX for efficient partial page updates
- Optimize images and assets appropriately
- Follow existing patterns for lazy loading and caching
- Use htmx for information updates and reloads, use javascript for interactivity

#### Caching
- Leantime uses the Laravel cache either file-based or Redis.
- Cache should be used wherever expensive operations are happening.
- When Redis is available, check if admin has chosen Redis and auto-load config via respective ServiceProvider.

## Development Practices

### Plugin System

Leantime has a comprehensive plugin system that allows extending core functionality:

1. **Plugin Architecture**:
   - Plugins reside in the `app/Plugins` directory (git submodule to private repo for commercial plugins)
   - Each plugin is a self-contained package with its own domain structure
   - Plugins can have their own vendors through Composer
   - Two plugin formats: folder-based and phar-based (for marketplace plugins)

2. **Plugin Registration** (`register.php`):
   - Registers event listeners and filters via `EventDispatcher`
   - The `Registration` service (`Domain\Plugins\Services\Registration`) provides a fluent API:
     ```php
     $registration = new Registration('MyPlugin');
     $registration->registerMiddleware([MyMiddleware::class]);
     $registration->registerLanguageFiles(['en-US', 'de-DE']);
     $registration->addMenuItem([...], 'project', ['main', 'submenu-key']);
     $registration->addCss(['app.css']);
     $registration->addHeaderJs(['vendor.js']);
     $registration->addFooterJs(['app.js']);
     ```

3. **Plugin Loading Order**:
   - **System plugins** (from `LEAN_PLUGINS` env): Loaded at boot during `discoverListeners()`, before middleware. Cannot be disabled via UI.
   - **User plugins**: Loaded when `LoadPlugins` middleware fires (after session, install check, update check)
   - Plugin `routes.php` files are loaded via `RouteLoader`

4. **Plugin Types**:
   - System: Core enabled plugins defined in config. Always loaded, cannot be disabled via UI, load earlier in the stack
   - Marketplace: From marketplace.leantime.io. Delivered as phar packages, require license key validation
   - Custom Folders: Regular plugins or plugins in development

5. **Plugin Lifecycle**: `discoverNewPlugins()` -> `installPlugin()` -> `enablePlugin()` -> `disablePlugin()` -> `removePlugin()`. Each plugin service class can implement `install()`, `uninstall()`, `enable()`, `disable()` hooks. A plugin has to be turned off before `removePlugin()`, which deletes its files too. With `LEAN_PLUGINS_READ_ONLY` (off by default, for installs that share one `app/Plugins`) everything that writes to the plugin folder throws `PluginChangeRefusedException` (`Plugins::refuseWhenReadOnly()`); turning plugins on and off still works.

6. **Plugin license keys and validation**:
   - Plugins can be purchased from the marketplace (marketplace.leantime.io).
   - Each plugin needs to be installed with a license key which is stored in the database
   - License Keys are perpetual however they are restricted by the number of users.
   - Leantime checks number of active users in the system regularly and against the server.
   - If a system has more users than allowed for a plugin the plugin is disabled. Data remains in the database
   - Daily cron validates all marketplace plugin licenses
   - The install ID (`Setting::getCompanyId()`) never changes once stored; it returns null when the database can't be read, and the caller then skips its marketplace or telemetry call. `zp_plugins.activatedInstallId` holds the ID a plugin was activated with; deactivation releases that one

7. **Compatibility and failure guard** (`app/Core/Plugins`):
   - Plugins declare the Leantime versions they support in composer.json: `"extra": {"leantime": {"requires": ">=3.12 <4.0"}}` (Composer constraint, checked with composer/semver). Plugins that declare nothing count as `>=3.0 <4.0` (`PluginCompatibility::UNDECLARED_RANGE`).
   - System plugins (`LEAN_PLUGINS`) are not guarded: the deployment that configures them owns their compatibility (the updater still lists them).
   - `Plugins::getEnabledPlugins()` (the source for register files, routes, views, console) drops plugins that don't support the running version; they stay enabled in the DB, show "Not compatible" in My Apps, can't be enabled, and admins are notified once per plugin version + Leantime version. The cache key includes the app version, so a core update re-checks on the first request.
   - `PluginCrashBreaker` (called from `ExceptionHandler::render`): a plugin that causes 5 request-failing errors (5xx / uncaught, attributed by stack trace or view path) within 10 minutes is disabled locally (license stays activated) and admins are notified.
   - `system:update` lists enabled plugins that don't support the target version before updating and leaves them disabled afterwards.
   - Updates (marketplace/phar plugins): `Plugins::checkForUpdates()` (daily cron `plugins:checkUpdates` + "Check for updates" in My Apps) asks the marketplace for the newest release whose range includes this version, stores it in setting `plugins.availableUpdates`, and notifies admins once per version. `updatePlugin($id)` reuses the stored license key; the update keeps the replaced version in `storage/app/plugins-previous/{Folder}`, runs `plugin:verify {Folder} --json` in a fresh process (the running one still holds the old phar), and restores the previous version if the new one doesn't load. Installs/updates keep ONE `zp_plugins` row per folder (migration 30530 merged the duplicates older updates left).
   - Automatic updates: off by default (setting `plugins.autoUpdate`, toggle in My Apps). The daily `plugins:checkUpdates` job runs `runScheduledUpdates()`: check, then install minor/patch releases only (major ones wait for an admin), each reported to the admins. The check asks the marketplace in one `ltmp-api/latest?identifiers=…&lt-v=…` request when available, else per plugin via `details`.

8. **Refactoring Considerations**:
   - Move away from string-based event hooks to class-based events
   - Implement a more robust dependency management system
   - Standardize plugin activation/deactivation hooks
   - Add versioning and compatibility checking
   - Plugin updates should be handled automatically without having to enter license keys

### Event System
Features should use the event system to maintain loose coupling between components. Event System is custom extension of Laravel events and also includes options for filters. See the Event System section under Architecture Details for full documentation.

### Routing
Leantime has dual routing: Laravel routes (preferred for new code) and legacy Frontcontroller (convention-based URL-to-class mapping). See HTTP Layer Architecture for details.

### Testing
Code should be tested using:
- PHPStan for static analysis (currently level 0)
- Laravel Pint for code style (primary tool; PHPCS also configured but Pint is preferred)
- Codeception v5.1 for both unit and acceptance testing
- Test groups: `api`, `timesheet`, `login`, `ticket`, `user`

## Specific Code Style Guidelines

### Code Style
We use Laravel Pint for code style (config at `.pint/pint.json`).

### Backwards Compatibility
Unless specifically called out DO NOT keep any old code or build any sort of backwards compatibility.

### Configs
All laravel configs need to be stored in the laravelConfig file inside the core configuration folder. Any variables that should be editable by the user should be
added to the sample.env file and exposed via `LEAN_*`. We do not load any custom php configs from the root config folder and as such things like artisan publish will not publish configs correctly. Instead the content needs to be added to laravelConfig.
When redis is available for a certain service (queue, cache, sessions etc) we should check if the admin has chosen to use redis and then automatically load the redis config via the respective serviceProvider.

### Error Logging
When logging errors ALWAYS use the Log Facade (ensure it's included in the use statements).
Example: `Log::error($exception)`

DO NOT use the helper functions error_log()

### Strict types
- Use strict types where ever possible (for returns and for parameters)
- When creating arrays evaluate whether a model/object should be used and create one if deemed appropriate

### Comments
- Add valid phpDoc comments to all methods and classes.
- For each method that is changed verify that PhpDoc comment exists and is aligned
- Methods in services that should be available to our jsonRPC should include the @api doc comment

### DateTime Handling
Always use `CarbonImmutable` or the `dtHelper()` function class for all things datetime and have various macros to help with common date formats.
As a general rule all dates from the database are assumed to be in UTC and in the format YYYY-MM-DD HH:MM:SS
Dates coming from the frontend/user are assumed in the user's timezone and their respective date format.
We have a DateTimeHelper class to parse common datetime formats we find, the dateTimeHelper should be used in most cases.

### Layer enforcement
- Controllers should only call services NOT repositories. If a repo call is detected it should be refactored.
- Services can call repositories
- Be careful when calling domain services in other domain services as circular references can happen
- Services should validate input and throw exceptions when validation fails
