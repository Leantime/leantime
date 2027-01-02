<?php

namespace Unit\app\Domain\Oauth\Services;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\ClientRepository;
use League\OAuth2\Server\AuthorizationServer;
use Leantime\Core\Auth\OAuth\OAuthTokenStore;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Oauth\Events\OAuthRedirectPrefixesFilter;
use Leantime\Domain\Oauth\Services\OAuthServer;
use Unit\TestCase;

/**
 * The parts of the OAuth server that decide what clients may do: which redirect URLs can be
 * registered (Claude, ChatGPT, loopback, opt-in extras, prefixes added by plugins), what dynamic
 * registration accepts, and the discovery documents MCP clients read first.
 */
final class OAuthServerTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private array $dispatcherSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (['filterRegistry', 'available_hooks', 'patternMatchCache', 'compiledPatternCache', 'filterRegistryVersion'] as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    /**
     * @param  array<int, mixed>  $prefixes
     */
    private function pluginAdds(array $prefixes): void
    {
        EventDispatcher::add_filter_listener(
            OAuthRedirectPrefixesFilter::class,
            fn (array $collected, OAuthRedirectPrefixesFilter $filter): array => [...$collected, ...$prefixes]
        );
    }

    private function server(string $extraRedirectDomains = '', string $customSchemes = '', ?ClientRepository $clients = null): OAuthServer
    {
        $config = app(Environment::class);
        $config->set('oauthRedirectDomains', $extraRedirectDomains);
        $config->set('oauthCustomSchemes', $customSchemes);

        return new OAuthServer(
            $this->makeEmpty(AuthorizationServer::class),
            $clients ?? $this->makeEmpty(ClientRepository::class),
            $config,
            $this->makeEmpty(OAuthTokenStore::class),
            $this->makeEmpty(CacheRepository::class)
        );
    }

    public function test_claude_and_chatgpt_callbacks_are_allowed(): void
    {
        $server = $this->server();

        $this->assertTrue($server->isAllowedRedirectUri('https://claude.ai/api/mcp/auth_callback'));
        $this->assertTrue($server->isAllowedRedirectUri('https://claude.com/api/mcp/auth_callback'));
        $this->assertTrue($server->isAllowedRedirectUri('https://chatgpt.com/connector_platform_oauth_redirect'));
        $this->assertTrue($server->isAllowedRedirectUri('https://chatgpt.com/connector/oauth/abc123'));
    }

    public function test_loopback_redirects_are_allowed_on_any_port(): void
    {
        $server = $this->server();

        $this->assertTrue($server->isAllowedRedirectUri('http://localhost:6274/oauth/callback'));
        $this->assertTrue($server->isAllowedRedirectUri('http://127.0.0.1:33418/callback'));
        $this->assertTrue($server->isAllowedRedirectUri('http://[::1]:8080/cb'));
    }

    public function test_lookalike_and_unlisted_redirects_are_refused(): void
    {
        $server = $this->server();

        $this->assertFalse($server->isAllowedRedirectUri('https://claude.ai.evil.com/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://evil.com/https://claude.ai/'));
        $this->assertFalse($server->isAllowedRedirectUri('https://user:pw@claude.ai/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://claude.ai/cb#fragment'));
        $this->assertFalse($server->isAllowedRedirectUri('http://claude.ai/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('http://evil.com/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('javascript:alert(1)'));
        $this->assertFalse($server->isAllowedRedirectUri('cursor://anysphere.cursor-retrieval/oauth/callback'));
    }

    public function test_extra_domains_and_custom_schemes_are_opt_in(): void
    {
        $server = $this->server('https://ai.example.com/, http://insecure.example.com/', 'cursor, javascript, https');

        $this->assertTrue($server->isAllowedRedirectUri('https://ai.example.com/oauth/callback'));
        $this->assertFalse($server->isAllowedRedirectUri('http://insecure.example.com/cb'), 'Only https extras are honoured.');
        $this->assertTrue($server->isAllowedRedirectUri('cursor://anysphere.cursor-retrieval/oauth/callback'));
        $this->assertFalse($server->isAllowedRedirectUri('javascript://x/alert(1)'), 'Dangerous schemes can never be opted in.');
    }

    public function test_without_plugin_prefixes_only_the_built_in_and_configured_prefixes_are_allowed(): void
    {
        $server = $this->server('https://ai.example.com/');

        $this->assertTrue($server->isAllowedRedirectUri('https://claude.ai/api/mcp/auth_callback'));
        $this->assertTrue($server->isAllowedRedirectUri('https://ai.example.com/oauth/callback'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/cb'));
    }

    public function test_a_plugin_can_add_a_redirect_prefix(): void
    {
        $this->pluginAdds(['https://callback.example.com/oauth/']);
        $server = $this->server();

        $this->assertTrue($server->isAllowedRedirectUri('https://callback.example.com/oauth/cb'));
        $this->assertTrue($server->isAllowedRedirectUri('https://CALLBACK.example.com/oauth/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/other/cb'), 'Only the path under the prefix is allowed.');
        $this->assertTrue($server->isAllowedRedirectUri('https://claude.ai/api/mcp/auth_callback'), 'Built-in prefixes still work.');
    }

    public function test_plugin_prefixes_never_match_lookalike_hosts(): void
    {
        $this->pluginAdds(['https://callback.example.com']);
        $server = $this->server();

        $this->assertTrue($server->isAllowedRedirectUri('https://callback.example.com/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com.evil.test/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.comevil.test/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com@evil.test/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://evil.test/https://callback.example.com/'));
    }

    public function test_dot_segments_cannot_leave_the_allowed_path(): void
    {
        $this->pluginAdds(['https://callback.example.com/oauth/']);
        $server = $this->server();

        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/../other/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/%2e%2e/other/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/%2E./other/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/.%2e/other/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/..'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/..\\other/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/oauth/./cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://claude.ai/api/../../evil/cb'), 'Built-in prefixes get the same check.');
        $this->assertTrue($server->isAllowedRedirectUri('https://callback.example.com/oauth/cb..v2/x.y'), 'Dots inside a segment are fine.');
    }

    public function test_plugin_prefixes_must_be_https(): void
    {
        $this->pluginAdds(['http://callback.example.com/', 'ftp://callback.example.com/', 'callback.example.com/']);
        $server = $this->server();

        $this->assertFalse($server->isAllowedRedirectUri('http://callback.example.com/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/cb'));
    }

    public function test_bad_plugin_prefixes_are_ignored_and_logged_without_their_value(): void
    {
        $logged = [];
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            Log::shouldReceive($level)->andReturnUsing(function ($message, $context = []) use (&$logged): void {
                $logged[] = $message.' '.json_encode($context, JSON_UNESCAPED_SLASHES);
            });
        }

        $this->pluginAdds([
            42,
            null,
            '',
            'https://',
            'https:///no-host',
            'https://user:secret-token@callback.example.com/',
            'https://callback.example.com/cb?token=secret-token',
            'https://callback.example.com/cb#secret-token',
            'https://evil.test\\.callback.example.com/',
            "https://callback.example.com/\nsecret-token",
            'javascript://callback.example.com/',
            'https://good.example.com/oauth/',
        ]);
        $server = $this->server();

        $this->assertTrue($server->isAllowedRedirectUri('https://good.example.com/oauth/cb'), 'Valid entries next to bad ones still work.');
        $this->assertFalse($server->isAllowedRedirectUri('https://anything.example.org/cb'), 'A bare "https://" never opens every host.');
        $this->assertFalse($server->isAllowedRedirectUri('https://callback.example.com/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('https://evil.test/cb'));

        $this->assertNotEmpty($logged, 'Ignored entries are logged.');
        foreach ($logged as $line) {
            $this->assertStringContainsString('ignored 11 redirect prefix', $line);
            $this->assertStringNotContainsString('secret-token', $line);
            $this->assertStringNotContainsString('callback.example.com', $line);
        }
    }

    public function test_a_plugin_cannot_remove_built_in_or_configured_prefixes(): void
    {
        EventDispatcher::add_filter_listener(OAuthRedirectPrefixesFilter::class, fn (): array => []);
        EventDispatcher::add_filter_listener(OAuthRedirectPrefixesFilter::class, function (): array {
            throw new \RuntimeException('broken plugin');
        });
        $server = $this->server('https://ai.example.com/');

        $this->assertTrue($server->isAllowedRedirectUri('https://claude.ai/api/mcp/auth_callback'));
        $this->assertTrue($server->isAllowedRedirectUri('https://chatgpt.com/connector/oauth/abc123'));
        $this->assertTrue($server->isAllowedRedirectUri('https://ai.example.com/oauth/callback'));
    }

    public function test_configured_and_plugin_prefixes_work_together(): void
    {
        $this->pluginAdds(['https://callback.example.com/oauth/']);
        $server = $this->server('https://ai.example.com/, http://insecure.example.com/');

        $this->assertTrue($server->isAllowedRedirectUri('https://ai.example.com/oauth/callback'));
        $this->assertTrue($server->isAllowedRedirectUri('https://callback.example.com/oauth/cb'));
        $this->assertFalse($server->isAllowedRedirectUri('http://insecure.example.com/cb'));
    }

    public function test_registration_refuses_bad_metadata_without_creating_a_client(): void
    {
        $clients = $this->makeEmpty(ClientRepository::class, [
            'createAuthorizationCodeGrantClient' => \Codeception\Stub\Expected::never(),
        ]);
        $server = $this->server(clients: $clients);

        $this->assertSame('invalid_redirect_uri', $server->registerClient([])['body']['error']);
        $this->assertSame('invalid_redirect_uri', $server->registerClient(['redirect_uris' => 'https://claude.ai/cb'])['body']['error']);
        $this->assertSame('invalid_redirect_uri', $server->registerClient(['redirect_uris' => ['https://evil.com/cb']])['body']['error']);
        $this->assertSame('invalid_client_metadata', $server->registerClient([
            'redirect_uris' => ['https://claude.ai/cb'],
            'grant_types' => ['client_credentials'],
        ])['body']['error']);
        $this->assertSame('invalid_client_metadata', $server->registerClient([
            'redirect_uris' => ['https://claude.ai/cb'],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ])['body']['error']);
    }

    public function test_authorization_server_metadata_advertises_what_mcp_clients_need(): void
    {
        $metadata = $this->server()->authorizationServerMetadata();
        $issuer = rtrim(BASE_URL, '/');

        $this->assertSame($issuer, $metadata['issuer']);
        $this->assertSame($issuer.'/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame($issuer.'/oauth/token', $metadata['token_endpoint']);
        $this->assertSame($issuer.'/oauth/register', $metadata['registration_endpoint']);
        $this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
        $this->assertSame(['none'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertTrue($metadata['authorization_response_iss_parameter_supported']);
        $this->assertNotContains('client_credentials', $metadata['grant_types_supported']);
    }

    public function test_protected_resource_metadata_describes_mcp_only(): void
    {
        $server = $this->server();
        $issuer = rtrim(BASE_URL, '/');

        $this->assertSame($issuer.'/mcp', $server->protectedResourceMetadata('mcp')['resource']);
        $this->assertSame($issuer.'/mcp', $server->protectedResourceMetadata(null)['resource']);
        $this->assertSame([$issuer], $server->protectedResourceMetadata('mcp')['authorization_servers']);
        $this->assertNull($server->protectedResourceMetadata('api/jsonrpc'));
    }
}
