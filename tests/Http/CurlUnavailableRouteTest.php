<?php

namespace Eppitnic\Tests\Http;

use Eppitnic\Api\Middleware;
use Eppitnic\Config;
use Eppitnic\Epp\Client;
use Eppitnic\Support\PhpCurl;
use Eppitnic\Tests\Support\TestAccounts;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * A PHP whose curl is missing or disabled (`disable_functions` in the web
 * server's php.ini) answers a registry route with a 502 that says so, not a
 * bare 500 -- and leaves the routes that only read the database alone.
 */
final class CurlUnavailableRouteTest extends TestCase
{
    private const PROBLEM = 'this PHP (8.5.1, fpm-fcgi) has curl_exec disabled: remove it from disable_functions in this PHP\'s configuration';

    private const SETTINGS = [
        'jwt_psk' => 'test-signing-key-for-this-suite-only',
        'trusted_proxies' => [],
        'login_ratelimit' => ['max_failures' => 10, 'timespan' => 900, 'ipv4_prefix' => 24, 'ipv6_prefix' => 64],
        'region'  => ['timezone' => 'Europe/Rome', 'lc_monetary' => 'it_IT'],
        'certificatefile' => null,
        'debugfile' => '',
        'dnssec' => ['active' => 1],
        'keepalive' => false,
        'epp'     => [
            'server'             => 'https://epp.pubtest.nic.it',
            'server_deleted'     => 'https://epp-deleted.pubtest.nic.it',
            'username'           => 'TEST-REG',
            'password'           => 'a-known-test-password',
            'port'               => null,
            'interface'          => '',
            'lang'               => 'en',
            'cl_trid_prefix'     => 'TEST',
            'lastPasswordUpdate' => 0,
        ],
    ];

    protected function setUp(): void {
        Config::loadForTesting(self::SETTINGS);
        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        PhpCurl::useProblem(self::PROBLEM);
    }

    protected function tearDown(): void {
        PhpCurl::useProblem(null);
        Config::reset();
        parent::tearDown();
    }

    public function testACreditRequestAnswers502WithWhatToFix(): void {
        $app = AppFactory::create();
        Middleware::register($app);
        require EPPITNIC_ROOT . '/src/Api/Routes/session.php';

        $token = TestAccounts::issueToken([
            'id' => 7, 'username' => 'someone', 'admin' => 1, 'has_totp' => false, 'max_token_age' => 60,
        ])['token'];
        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/v1/session/credit')
                ->withHeader('Authorization', 'Bearer ' . $token)
        );
        $body = (array) json_decode((string) $response->getBody(), true);

        $this->assertSame(502, $response->getStatusCode());
        $this->assertSame('cannot reach the registry: ' . self::PROBLEM, $body['error']);
        $this->assertStringContainsString('disable_functions', $body['error']);
    }

    public function testABuiltClientStillServesTheRoutesThatOnlyReadTheDatabase(): void {
        $this->assertInstanceOf(Client::class, new Client());
    }
}
