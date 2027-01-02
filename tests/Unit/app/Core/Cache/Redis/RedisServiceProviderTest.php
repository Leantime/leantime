<?php

namespace Unit\app\Core\Cache\Redis;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Leantime\Core\Cache\Redis\RedisServiceProvider;
use Unit\TestCase;

/**
 * phpredis expects the TLS options in two shapes: under "stream" for one server, flat for a cluster.
 * In the wrong shape they are ignored and the connection fails or isn't checked against the right CA.
 */
final class RedisServiceProviderTest extends TestCase
{
    private const TLS = ['cafile' => '/certs/ca.crt', 'verify_peer' => true, 'verify_peer_name' => true];

    public function test_a_ca_file_is_used_to_check_a_single_server(): void
    {
        $config = $this->configAfterRegister(caFile: '/certs/ca.crt', useCluster: false);

        $this->assertSame(['stream' => self::TLS], $config->get('redis.options.context'));
    }

    public function test_a_ca_file_is_used_to_check_every_cluster_connection(): void
    {
        $config = $this->configAfterRegister(caFile: '/certs/ca.crt', useCluster: true);

        foreach (['cache', 'installation', 'sessions'] as $connection) {
            $this->assertSame(self::TLS, $config->get("redis.clusters.{$connection}.options.context"));
        }
        // The default cluster takes the options that apply to every connection
        $this->assertSame(self::TLS, $config->get('redis.options.context'));
    }

    public function test_without_a_ca_file_the_connection_options_stay_as_they_are(): void
    {
        $this->assertSame([], $this->configAfterRegister(caFile: '', useCluster: false)->get('redis.options.context'));
    }

    private function configAfterRegister(string $caFile, bool $useCluster): Repository
    {
        $config = new class(['redis' => ['ssl_ca' => $caFile, 'options' => ['context' => []], 'default' => ['host' => '127.0.0.1', 'port' => 6379]]]) extends Repository
        {
            public bool $useCluster = false;
        };
        $config->useCluster = $useCluster;

        $app = new Container;
        $app->instance('config', $config);
        (new RedisServiceProvider($app))->register();
        $app->make('redis');

        return $config;
    }
}
