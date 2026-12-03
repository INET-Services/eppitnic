<?php

namespace Eppitnic\Tests\Unit;

use Eppitnic\Support\PhpCurl;
use PHPUnit\Framework\TestCase;

/**
 * What the admin is told when this PHP cannot make HTTP requests: which PHP
 * it is, and what to change.
 */
final class PhpCurlTest extends TestCase
{
    private const PHP = 'this PHP (' . PHP_VERSION . ', ' . PHP_SAPI . ')';

    protected function tearDown(): void {
        PhpCurl::useProblem(null);
        parent::tearDown();
    }

    public function testThereIsNoProblemWhenCurlIsLoadedAndNothingIsDisabled(): void {
        $this->assertNull(PhpCurl::describe(true, []));
    }

    public function testAMissingExtensionNamesThePackageOfThisPhp(): void {
        $this->assertSame(
            self::PHP . ' has no curl extension: install php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-curl for it',
            PhpCurl::describe(false, PhpCurl::FUNCTIONS)
        );
    }

    public function testADisabledFunctionIsNamed(): void {
        $this->assertSame(
            self::PHP . " has curl_exec disabled: remove it from disable_functions in this PHP's configuration",
            PhpCurl::describe(true, ['curl_exec'])
        );
    }

    public function testSeveralDisabledFunctionsAreListed(): void {
        $this->assertSame(
            self::PHP . " has curl_init, curl_exec disabled: remove them from disable_functions in this PHP's configuration",
            PhpCurl::describe(true, ['curl_init', 'curl_exec'])
        );
    }

    public function testTheRealStateOfThisPhpIsFine(): void {
        $this->assertNull(PhpCurl::problem());
    }

    public function testTheSeamForcesAProblemUntilItIsReset(): void {
        PhpCurl::useProblem('forced');
        $this->assertSame('forced', PhpCurl::problem());

        PhpCurl::useProblem(null);
        $this->assertNull(PhpCurl::problem());
    }
}
