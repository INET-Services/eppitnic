<?php

namespace Eppitnic\Tests\Unit;

use Eppitnic\PowerDns\CurlHttpClient;
use Eppitnic\Support\PhpCurl;
use PHPUnit\Framework\TestCase;

final class CurlHttpClientTest extends TestCase
{
    protected function tearDown(): void {
        PhpCurl::useProblem(null);
        parent::tearDown();
    }

    public function testAPhpWithoutCurlReportsItAsAFailureToConnect(): void {
        PhpCurl::useProblem('this PHP (8.5.1, fpm-fcgi) has curl_exec disabled: remove it from disable_functions');

        // the host does not resolve: had this tried the network, the error would say so
        $answer = (new CurlHttpClient())->request('GET', 'https://never.invalid/', [], null);

        $this->assertSame(
            ['status' => 0, 'body' => '', 'error' => 'this PHP (8.5.1, fpm-fcgi) has curl_exec disabled: remove it from disable_functions', 'headers' => []],
            $answer
        );
    }
}
