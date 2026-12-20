<?php

namespace Eppitnic\Tests\Http;

use Eppitnic\Api\Middleware;
use Eppitnic\Config;
use Eppitnic\Tests\Support\TestAccounts;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RedBeanPHP\R;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The export keeps a domain whose registrant is not stored locally, names the
 * reseller and holds what the list shows plus deleted domains; autocomplete
 * takes % and _ in its term literally.
 */
// domain.php declares functions: each test loads it in a process of its own
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DomainListQueriesTest extends TestCase
{
    private \Slim\App $app;

    protected function setUp(): void {
        Config::loadForTesting(['jwt_psk' => 'test-signing-key-for-this-suite-only']);

        if ( ! R::hasDatabase('default')) {
            R::setup('sqlite::memory:');
        }
        foreach (['domains', 'contacts', 'transfers', 'resellers'] as $table) {
            R::exec("DROP TABLE IF EXISTS {$table}");
        }
        R::exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, reseller_id INTEGER, registrant TEXT,
                 active INTEGER DEFAULT 1, authinfo TEXT, cr_date TEXT, ex_date TEXT)');
        R::exec('CREATE TABLE contacts (id INTEGER PRIMARY KEY, handle TEXT, org TEXT, name TEXT, email TEXT)');
        R::exec("CREATE TABLE transfers (id INTEGER PRIMARY KEY, domain TEXT, reseller_id INTEGER,
                 registrant TEXT, authinfo TEXT, status TEXT NOT NULL DEFAULT 'pending')");
        TestAccounts::ensureReseller(2, 'Acme');
        R::exec("INSERT INTO contacts (handle, name, email) VALUES ('KNOWN', 'Mario', 'm@example.it')");
        R::exec("INSERT INTO domains (domain, reseller_id, registrant) VALUES
                 ('with-contact.it', 2, 'KNOWN'), ('without-contact.it', 2, 'ELSEWHERE'),
                 ('a_b.it', 2, 'KNOWN'), ('axb.it', 2, 'KNOWN'), ('100%.it', 2, 'KNOWN'), ('1000.it', 2, 'KNOWN')");
        R::exec("INSERT INTO transfers (domain, reseller_id, status) VALUES ('in.it', 2, 'pending'), ('back.it', 2, 'cancelled')");

        $this->app = AppFactory::create();
        Middleware::register($this->app);
        $app = $this->app;
        require EPPITNIC_ROOT . '/src/Api/Routes/domain.php';
    }

    private function get(string $path): ResponseInterface {
        $token = TestAccounts::issueToken([
            'id' => 4, 'role' => 'user', 'reseller_id' => 2, 'has_totp' => false, 'max_token_age' => 60,
        ])['token'];

        return $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', "http://localhost{$path}")
                ->withHeader('Authorization', "Bearer {$token}")
        );
    }

    /** @return string[] */
    private function autocomplete(string $term): array {
        return json_decode((string) $this->get('/v1/domains/autocomplete?term=' . urlencode($term))->getBody(), true)['domains'];
    }

    public function testTheExportKeepsADomainWhoseRegistrantIsNotStoredLocally(): void {
        $csv = (string) $this->get('/v1/domains/export')->getBody();

        $this->assertStringContainsString('with-contact.it', $csv);
        $this->assertStringContainsString('without-contact.it', $csv);
    }

    /** @return array<int, array<string, string>> the export's rows, by column title */
    private function export(): array {
        $body = (string) $this->get('/v1/domains/export')->getBody();
        $lines = explode("\n", trim(substr($body, strlen("\u{FEFF}"))));
        $rows = array_map(static fn(string $line) => str_getcsv($line, ';', '"', ''), $lines);
        $titles = array_shift($rows);
        return array_map(static fn(array $row) => array_combine($titles, $row), $rows);
    }

    public function testTheExportStartsWithOneUtf8Bom(): void {
        $csv = (string) $this->get('/v1/domains/export')->getBody();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame(1, substr_count($csv, "\xEF\xBB\xBF"));
    }

    public function testTheExportNamesTheResellerAndKeepsDeletedDomains(): void {
        R::exec("INSERT INTO domains (domain, reseller_id, registrant, active) VALUES ('gone.it', 2, 'KNOWN', 0)");

        $rows = array_column($this->export(), null, 'Domain');

        $this->assertSame('0', $rows['gone.it']['Active']);
        $this->assertSame('Acme', $rows['gone.it']['Reseller']);
        $this->assertSame('Acme', $rows['with-contact.it']['Reseller']);
    }

    public function testTheExportHoldsTheTransferInsTheListShows(): void {
        R::exec("UPDATE transfers SET registrant = 'KNOWN', authinfo = 's3cret' WHERE domain = 'in.it'");
        // already ours, so the list shows the domain and not its old request
        R::exec("INSERT INTO transfers (domain, reseller_id) VALUES ('axb.it', 2)");
        R::exec("INSERT INTO transfers (domain, reseller_id) VALUES ('theirs.it', 3)");

        $rows = $this->export();
        $names = array_column($rows, 'Domain');
        $byName = array_column($rows, null, 'Domain');

        $this->assertSame(['', 'Mario', 'Acme', 's3cret'], [
            $byName['in.it']['Active'], $byName['in.it']['Registrant Name'],
            $byName['in.it']['Reseller'], $byName['in.it']['Auth-Info'],
        ]);
        $this->assertContains('back.it', $names);
        $this->assertSame(1, array_count_values($names)['axb.it']);
        $this->assertNotContains('theirs.it', $names);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
    }

    public function testUnderscoreAndPercentAreLiteralInTheTerm(): void {
        $this->assertSame(['a_b.it'], $this->autocomplete('a_b'));
        $this->assertSame(['100%.it'], $this->autocomplete('100%'));
        $this->assertSame([], $this->autocomplete('%%'));
    }

    public function testTransferInsAreLabelledByStatus(): void {
        $this->assertSame(['back.it (transfer-in cancelled)'], $this->autocomplete('back'));
        $this->assertSame(['in.it (transfer-in)'], $this->autocomplete('in.it'));
    }
}
