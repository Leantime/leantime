<?php

namespace Leantime\Core\Cache;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\CacheServiceProvider as LaravelCacheServiceProvider;
use Illuminate\Cache\MemcachedConnector;
use Illuminate\Cache\RateLimiter;
use Symfony\Component\Cache\Adapter\Psr16Adapter;

class CacheServiceProvider extends LaravelCacheServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {

        $this->app->singleton('cache', function ($app): CacheManager {

            // Now that we know where the instance is bing called from
            // Let's add a domain level cache.
            $domainCacheName = get_domain_key();

            $app['config']->set('cache.stores.'.$domainCacheName, [
                'driver' => 'file',
                'path' => storage_path('framework/cache/'.$domainCacheName.'/data'),
            ]);

            // If redis is set up let's use redis as cache
            if ($app['config']['useRedis']) {

                $app['config']->set('cache.prefix', '');

                // Default driver just in case it is being asked for
                $app['config']->set('cache.stores.redis.driver', 'redis');
                $app['config']->set('cache.stores.redis.connection', 'cache');

                // Only needed when using sessions with redis
                $app['config']->set('cache.stores.sessions.driver', 'redis');
                $app['config']->set('cache.stores.sessions.connection', 'sessions');

                $app['config']->set('cache.stores.installation.driver', 'redis');
                $app['config']->set('cache.stores.installation.connection', 'installation');

                $app['config']->set('cache.stores.'.$domainCacheName.'.driver', 'redis');
                $app['config']->set('cache.stores.'.$domainCacheName.'.connection', 'cache');
                $app['config']->set('cache.stores.'.$domainCacheName.'.prefix', ''.$domainCacheName.':');

            }

            $cacheManager = new \Illuminate\Cache\CacheManager($app);
            $cacheManager->setDefaultDriver($domainCacheName);

            return $cacheManager;
        });

        $this->app->singleton('cache.store', function ($app) {
            return $app['cache']->driver();
        });

        $this->app->singleton('cache.psr6', function ($app): Psr16Adapter {
            return new Psr16Adapter($app['cache.store']);
        });

        $this->app->singleton('memcached.connector', function (): MemcachedConnector {
            return new MemcachedConnector;
        });

        $this->app->singleton(RateLimiter::class, function ($app): RateLimiter {
            return new RateLimiter($app->make('cache')->driver(
                $app['config']->get('cache.limiter')
            ));
        });

    }

    public function provides()
    {
        return [
            'cache', 'cache.store', 'cache.psr6', RateLimiter::class,
        ];
    }
}
