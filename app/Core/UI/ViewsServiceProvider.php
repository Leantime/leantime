<?php

namespace Leantime\Core\UI;

use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\DynamicComponent;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\FileEngine;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewServiceProvider as LaravelViewServiceProvider;
use Leantime\Core\Files\CompiledPhp;
use Leantime\Core\Sessions\PathManifestRepository;

class ViewsServiceProvider extends LaravelViewServiceProvider
{
    protected $viewPaths;

    protected $pathRepo;

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {

        $this->app['config']->set('view.compiled', storage_path('framework/views'));
        $this->app['config']->set('view.cache', true);
        $this->app['config']->set('view.compiled_extension', 'php');

        $this->registerFactory();
        $this->registerViewFinder();
        $this->registerBladeCompiler();
        $this->registerEngineResolver();

        // Per-user UI states (accordions, sidebar widths …): one instance per request so the
        // states load once (UiState::all()).
        // Built without a connection on purpose: it connects on first use, so pages and tests
        // without a usable database still render (with default states).
        $this->app->scoped(UiState::class, fn (): UiState => new UiState);

        // The apps on the right-hand rail (core domains and plugins register into it).
        $this->app->singleton(SideApps\SideAppRegistry::class);

        $this->app->terminating(static function (): void {
            \Illuminate\View\Component::flushCache();
        });
    }

    /**
     * Register the view environment.
     *
     * @return void
     */
    public function registerFactory()
    {
        $this->app->singleton('view', function ($app) {
            // Next we need to grab the engine resolver instance that will be used by the
            // environment. The resolver will be used by an environment to get each of
            // the various engine implementations such as plain PHP or Blade engine.
            $resolver = $app['view.engine.resolver'];

            $finder = $app['view.finder'];

            $factory = $this->createFactory($resolver, $finder, $app['events']);

            // Legacy template extensions — still needed for plugins with .tpl.php/.sub.php/.inc.php
            array_map(fn (string $ext) => $factory->addExtension($ext, 'php'), ['inc.php', 'sub.php', 'tpl.php']);

            // Use blade engine for all things blade (registered last to take priority)
            $factory->addExtension('blade.php', 'blade');

            // We will also set the container instance on this view environment since the
            // view composers may be classes registered in the container, which allows
            // for great testable, flexible composers for the application developer.
            $factory->setContainer(app());

            $factory->share('app', $app);

            // Find and set composers
            $composers = $this->getComposerPaths();
            foreach ($composers as $key => $composerClass) {
                if (
                    (is_subclass_of($composerClass, \Leantime\Core\UI\Composer::class)
                        || is_subclass_of($composerClass, \Leantime\Core\Controller\Composer::class))
                    &&

                    ! (new \ReflectionClass($composerClass))->isAbstract()
                ) {
                    $factory->composer($composerClass::$views, $composerClass);
                }
            }

            $app->terminating(static function (): void {
                \Illuminate\View\Component::forgetFactory();
            });

            return $factory;
        });
    }

    /**
     * Create a new Factory Instance.
     *
     * @param  \Illuminate\View\Engines\EngineResolver  $resolver
     * @param  \Illuminate\View\ViewFinderInterface  $finder
     * @param  \Illuminate\Contracts\Events\Dispatcher  $events
     * @return \Illuminate\View\Factory
     */
    protected function createFactory($resolver, $finder, $events)
    {
        return new Factory($resolver, $finder, $events);
    }

    /**
     * Register the view finder implementation.
     *
     * @return void
     */
    public function registerViewFinder()
    {
        $this->app->bind('view.finder', function ($app): FileViewFinder {

            $fileViewFinder = new FileViewFinder($app['files'], []);

            $this->viewPaths = $this->getViewPaths();

            array_map([$fileViewFinder, 'addNamespace'], array_keys($this->viewPaths), array_values($this->viewPaths));

            return $fileViewFinder;
        });
    }

    /**
     * Register the Blade compiler implementation.
     *
     * @return void
     */
    public function registerBladeCompiler()
    {
        $this->app->singleton('blade.compiler', function ($app) {
            $compiler = new BladeCompiler(
                $app->make(CompiledPhp::class),
                $app['config']['view.compiled'],
                $app->basePath(),
                $app['config']->get('view.cache', true),
                $app['config']->get('view.compiled_extension', 'php'),
            );

            if (! $this->viewPaths) {
                $this->viewPaths = $this->getViewPaths();
            }

            $namespaces = array_keys($this->viewPaths);
            array_map(
                [$compiler, 'anonymousComponentNamespace'],
                array_map(fn (int|string $namespace): string => "$namespace::components", $namespaces),
                $namespaces
            );

            // Class-based components (Type 3): map <x-{ns}::name> to a PHP component class when one
            // exists, transparently falling back to the anonymous blade file otherwise. Registration
            // is lazy, so a namespace whose class root does not exist (or whose plugin folder casing
            // differs) is harmless — the anonymous component is still used.
            foreach ($namespaces as $namespace) {
                if ($classNamespace = $this->componentClassNamespace($namespace)) {
                    $compiler->componentNamespace($classNamespace, $namespace);
                }
            }

            return tap($compiler, function ($blade): void {
                $blade->component('dynamic-component', DynamicComponent::class);
            });
        });
    }

    /**
     * Resolve the PHP class namespace that backs class-based (Type 3) Blade components for a given
     * view namespace, or null when the namespace has no class root.
     *
     * Maps: global/globals → Leantime\Views\Components; a domain → Leantime\Domain\{Studly}\View\Components;
     * a plugin → Leantime\Plugins\{Studly}\View\Components.
     */
    private function componentClassNamespace(string $namespace): ?string
    {
        if (in_array($namespace, ['global', 'globals', '__components'], true)) {
            return 'Leantime\\Views\\Components';
        }

        $studly = Str::studly($namespace);

        if (is_dir(APP_ROOT.'/app/Domain/'.$studly)) {
            return 'Leantime\\Domain\\'.$studly.'\\View\\Components';
        }

        if (is_dir(APP_ROOT.'/app/Plugins/'.$studly)) {
            return 'Leantime\\Plugins\\'.$studly.'\\View\\Components';
        }

        return null;
    }

    /**
     * Register the engine resolver instance.
     *
     * @return void
     */
    public function registerEngineResolver()
    {
        $this->app->singleton('view.engine.resolver', function (): EngineResolver {
            $resolver = new EngineResolver;

            // Next, we will register the various view engines with the resolver so that the
            // environment will resolve the engines needed for various views based on the
            // extension of view file. We call a method for each of the view's engines.
            foreach (['file', 'php', 'blade'] as $engine) {
                $this->{'register'.ucfirst($engine).'Engine'}($resolver);
            }

            return $resolver;
        });
    }

    /**
     * Register the file engine implementation.
     *
     * @param  \Illuminate\View\Engines\EngineResolver  $resolver
     * @return void
     */
    public function registerFileEngine($resolver)
    {
        $resolver->register('file', function (): FileEngine {
            return new FileEngine(Container::getInstance()->make('files'));
        });
    }

    /**
     * Register the PHP engine implementation.
     *
     * @param  \Illuminate\View\Engines\EngineResolver  $resolver
     * @return void
     */
    public function registerPhpEngine($resolver)
    {
        $resolver->register('php', function (): PhpEngine {
            return new PhpEngine(Container::getInstance()->make('files'));
        });
    }

    /**
     * Register the Blade engine implementation.
     *
     * @param  \Illuminate\View\Engines\EngineResolver  $resolver
     * @return void
     */
    public function registerBladeEngine($resolver)
    {
        $resolver->register('blade', function (): CompilerEngine {
            $app = Container::getInstance();

            $compiler = new CompilerEngine(
                $app->make('blade.compiler'),
                $app->make('files'),
            );

            $app->terminating(static function () use ($compiler): void {
                $compiler->forgetCompiledOrNotExpired();
            });

            return $compiler;
        });
    }

    /**
     * The view composer classes to register: app and domain composers plus those of enabled plugins.
     *
     * Cached in the composerPaths manifest (cleared when plugins change). When the enabled plugins can't
     * be read, this request gets the app composers only and nothing is cached: the manifest never
     * expires, so caching that list would leave every plugin view without its composer data until the
     * file is deleted by hand.
     *
     * @return array Composer class names
     *
     * @throws BindingResolutionException
     */
    public function getComposerPaths(): array
    {
        $pathRepo = app()->make(PathManifestRepository::class);

        if ($cachedComposers = $pathRepo->loadManifest('composerPaths')) {
            return $cachedComposers;
        }

        $appComposerFiles = collect(glob(APP_ROOT.'/app/Views/Composers/*.php'))
            ->concat(glob(APP_ROOT.'/app/Domain/*/Composers/*.php'));

        $pluginComposerFiles = $this->discoverPluginComposerFiles();

        if ($pluginComposerFiles === null) {
            return $this->composerClassNames($appComposerFiles);
        }

        return $pathRepo->writeManifest(
            'composerPaths',
            $this->composerClassNames($appComposerFiles->concat($pluginComposerFiles))
        );
    }

    /**
     * Composer files of the enabled plugins (folder and phar), or null when the enabled plugins
     * can't be read.
     */
    private function discoverPluginComposerFiles(): ?\Illuminate\Support\Collection
    {
        try {
            $pluginService = $this->app->make(\Leantime\Core\Plugins\Plugins::class);
            $enabledPluginPaths = $pluginService->getEnabledPluginPaths(strict: true);
        } catch (\Exception $e) {
            Log::warning('View composers: enabled plugins unavailable, plugin composers skipped for this request (not cached).', ['exception' => $e]);

            return null;
        }

        return collect($enabledPluginPaths)
            ->map(function ($pluginInfo): array {

                $composersPath = $pluginInfo['path'].'/Composers/';

                if ($pluginInfo['format'] === 'phar') {

                    if (! file_exists($pluginInfo['path'])) {
                        return [];
                    }

                    try {
                        $composers = [];
                        $pharComposers = collect(new \RecursiveIteratorIterator(new \Phar($composersPath, 0)));

                        foreach ($pharComposers as $path) {
                            $composers[] = 'Plugins/'.$pluginInfo['foldername'].'/Composers/'.$path->getFileName();
                        }

                        return $composers;
                    } catch (\Exception) {
                        return [];
                    }
                }

                return glob($composersPath.'*.php') ?: [];
            })
            ->flatten();
    }

    /**
     * Turns composer file paths (app/… or Plugins/…) into class names.
     */
    private function composerClassNames(\Illuminate\Support\Collection $composerFiles): array
    {
        return $composerFiles
            ->map(fn ($filepath) => Str::of($filepath)
                ->replace([APP_ROOT.'/app/', '.php'], ['', '', ''])
                ->replace('/', '\\')
                ->start($this->app->getNamespace())
                ->toString())
            ->all();
    }

    public function boot()
    {

        app('blade.compiler')->directive(
            'dispatchEvent',
            fn ($args): string => "<?php \$tpl->dispatchTplEvent($args); ?>",
        );

        app('blade.compiler')->directive(
            'dispatchFilter',
            fn ($args): string => "<?php echo \$tpl->dispatchTplFilter($args); ?>",
        );

        app('blade.compiler')->directive(
            'spaceless',
            fn ($args): string => '<?php ob_start(); ?>',
        );

        app('blade.compiler')->directive(
            'endspaceless',
            fn ($args): string => "<?php echo preg_replace('/>\\s+</', '><', ob_get_clean()); ?>",
        );

        app('blade.compiler')->directive(
            'formatDate',
            fn ($args): string => "<?php echo format($args)->date(); ?>",
        );

        app('blade.compiler')->directive(
            'formatTime',
            fn ($args): string => "<?php echo format($args)->time(); ?>",
        );

        app('blade.compiler')->directive(
            'displayNotification',
            fn ($args): string => '<?php echo $tpl->displayNotification(); ?>',
        );

    }

    public function getViewPaths()
    {
        $pathRepo = app()->make(PathManifestRepository::class);

        // Check if we're in a test environment
        if (app()->environment('testing')) {
            // Force regeneration of view paths in test environment
            return $this->discoverViewPaths();
        }

        if ($viewPaths = $pathRepo->loadManifest('viewPaths')) {
            return $viewPaths;
        }

        $storePaths = $this->discoverViewPaths();

        $viewPaths = $pathRepo->writeManifest('viewPaths', $storePaths);

        return $viewPaths;
    }

    /**
     * The plugin folders, without the files that are there too. A plugin's zip has no templates, and with
     * open_basedir PHP stops with an error when it is asked for a path inside a file.
     *
     * @return array<int, string>
     */
    private function pluginFolders(string $directory): array
    {
        return glob($directory.'/*', GLOB_ONLYDIR) ?: [];
    }

    private function discoverViewPaths()
    {
        $domainPaths = collect(glob($this->app->basePath().'/app/Domain/*'))
            ->mapWithKeys(function ($path): array {
                if (is_dir($path.'/Templates')) {
                    return [
                        $basename = strtolower(basename($path)) => [
                            "$path/Templates",
                        ],
                    ];
                }

                return [];
            });

        // Get all plugin paths (both enabled and disabled) since views are discovered at service provider registration
        // For view paths we need to include all plugins, not just enabled ones, to avoid database calls during registration
        $pluginPaths = collect($this->pluginFolders($this->app->basePath().'/app/Plugins'))
            ->mapWithKeys(function ($path): array {

                $pluginFolder = basename($path);

                // Check phar templates first
                $pharFile = APP_ROOT.'/app/Plugins/'.$pluginFolder.'/'.$pluginFolder.'.phar';
                if (is_file($pharFile) && is_dir('phar://'.$pharFile.'/Templates')) {
                    return [strtolower($pluginFolder) => ['phar://'.$pharFile.'/Templates']];
                }

                // Check folder templates
                $folderTemplatesPath = APP_ROOT.'/app/Plugins/'.$pluginFolder.'/Templates';
                if (is_dir($folderTemplatesPath)) {
                    return [strtolower($pluginFolder) => [$folderTemplatesPath]];
                }

                return [];
            });

        $storePaths = $domainPaths
            ->merge($pluginPaths)
            ->merge(['globals' => APP_ROOT.'/app/Views/Templates'])
            ->merge(['global' => APP_ROOT.'/app/Views/Templates'])
            ->merge(['__components' => $this->app['config']->get('view.compiled')])
            ->all();

        return $storePaths;
    }
}
