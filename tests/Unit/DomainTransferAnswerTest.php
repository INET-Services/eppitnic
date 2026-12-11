<?php

namespace Eppitnic\Tests\Unit;

use Eppitnic\Epp\Domain;
use Eppitnic\Tests\Support\CommandCatalog;
use Eppitnic\Tests\Support\EppTestCase;

/**
 * Approving or rejecting a transfer-out authorises against a domain we
 * sponsor: without an authinfo, the registry's own is read and sent. A request
 * has no such source and still needs one.
 */
final class DomainTransferAnswerTest extends EppTestCase
{
    public static function answers(): array {
        return ['approve' => ['approve', 'transferApprove'], 'reject' => ['reject', 'transferReject']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testWithoutAnAuthinfoTheRegistrysOwnIsSent(string $operation, string $method): void {
        $this->transport->queue(CommandCatalog::DOMAIN_INFO_RESPONSE);
        $this->transport->queue(CommandCatalog::OK_RESPONSE);

        $this->assertTrue((new Domain($this->nic))->$method('example-one.it'));

        $this->assertCount(2, $this->transport->requests);
        $this->assertStringContainsString('<domain:info', $this->transport->requests[0]);
        $this->assertStringContainsString("<transfer op=\"{$operation}\">", $this->transport->lastRequest());
        $this->assertStringContainsString('<domain:pw>AUTHINFO12345678</domain:pw>', $this->transport->lastRequest());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testAGivenAuthinfoIsSentWithoutReadingTheDomain(string $operation, string $method): void {
        $this->transport->queue(CommandCatalog::OK_RESPONSE);

        $this->assertTrue((new Domain($this->nic))->$method('example-one.it', 'GIVEN12345678901'));

        $this->assertCount(1, $this->transport->requests);
        $this->assertStringContainsString('<domain:pw>GIVEN12345678901</domain:pw>', $this->transport->lastRequest());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testAFailedReadIsTheError(string $operation, string $method): void {
        $this->transport->queue(CommandCatalog::loginRefusal('2303', 'Object does not exist', '', 'gone'));
        $domain = new Domain($this->nic);

        $this->assertFalse($domain->$method('example-one.it'));

        $this->assertCount(1, $this->transport->requests, 'nothing is answered without the code');
        $this->assertStringContainsString('2303', $domain->getError());
    }

    public function testARequestWithoutAnAuthinfoSendsNothing(): void {
        $domain = new Domain($this->nic);

        $this->assertFalse($domain->transfer('example-one.it', ''));

        $this->assertSame([], $this->transport->requests);
        $this->assertStringContainsString('authinfo', $domain->getError());
    }
}
