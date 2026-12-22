<?php

namespace Leantime\Core\Modules\Middleware;

use Closure;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ProjectModules;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks pages and HTMX fragments of modules that are switched off in the current project.
 *
 * Runs after CurrentProject, for Laravel routes and convention routes alike, and reads the
 * module and action from the path (/wiki/show, /hx/wiki/…). API and cron requests pass: JSON-RPC
 * is covered by the permission engine, which checks the project the call targets.
 *
 * An item's own window, autosave or form (a module's itemRoutes, with an id) passes too: another
 * tab may have switched the session to a project with the module off, and the item's service
 * checks the module in the item's own project.
 *
 * A blocked page redirects to /modulemanager/notavailable; a blocked HTMX or form request gets
 * a plain 404, since there is nothing the browser could show in its place.
 */
class ProjectModuleGate
{
    public function __construct(private ProjectModules $projectModules) {}

    /**
     * @param  \Closure(IncomingRequest): Response  $next
     */
    public function handle(IncomingRequest $request, Closure $next): Response
    {
        if (! session()->exists('userdata') || $request->isApiOrCronRequest()) {
            return $next($request);
        }

        $segments = $request->segments();

        if (($segments[0] ?? '') === 'hx') {
            array_shift($segments);
        }

        $moduleName = $segments[0] ?? '';
        $actionName = $segments[1] ?? 'index';

        if ($moduleName === '') {
            return $next($request);
        }

        $currentProjectId = (int) session('currentProject');
        $blockingModule = $this->projectModules->blockingRoute($moduleName, $actionName, $currentProjectId);

        if ($blockingModule === null || $this->actsOnAnItem($request, $blockingModule, $segments)) {
            return $next($request);
        }

        Log::info(sprintf('Module "%s" is off in project %d, blocked %s', $blockingModule->id, $currentProjectId, $request->getPathInfo()));

        if ($request->isHtmxRequest() || ! $request->isMethod('GET')) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return Frontcontroller::redirect(BASE_URL.'/modulemanager/notavailable?module='.urlencode($blockingModule->id));
    }

    /**
     * Whether the request opens or saves one item of the module by its id, on a route that checks
     * the item's own project. Page loads don't count: a page shows the session's project.
     *
     * @param  array<int, string>  $segments  Path segments without the leading "hx".
     */
    private function actsOnAnItem(IncomingRequest $request, Module $module, array $segments): bool
    {
        $isPageLoad = $request->isMethod('GET') && ! $request->ajax() && ! $request->isHtmxRequest();
        $idParameter = $module->itemIdParameter($segments[0], $segments[1] ?? 'index');

        if ($isPageLoad || $idParameter === null) {
            return false;
        }

        return (int) ($segments[2] ?? 0) > 0 || (int) $request->query->get($idParameter, 0) > 0;
    }
}
