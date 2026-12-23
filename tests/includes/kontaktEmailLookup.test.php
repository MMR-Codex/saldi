<?php
// tests/includes/kontaktEmailLookup.test.php
//
// getKontaktEmail() and getAllKontaktEmails() (includes/stdFunc/getKontaktEmail.php) choose the address an order,
// invoice, statement or reminder is mailed to. A customer's extra e-mail of one type (Ordre, say) must never stand in
// for another type: the lookup takes the type asked for, then the main e-mail (type hoved or no type), then
// adresser.email (Morten 2026-12-22, SST-1225).
//
// db_select(), db_fetch_array() and db_escape_string() are routed to an in-memory SQLite table, so the test needs no
// database server and runs in CI.
//
// History:
// 20261222 CL/SS SST-1225 Created.
// 20261222 CL/SS SST-1225 CodeRabbit: kontakt_email_is_primary() and the SQL condition agree on every type, a tab included.

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class kontaktEmailLookup extends TestCase
{
    private const CUSTOMER = 7;

    /**
     * Loads getKontaktEmail.php with the customer's adresser.email and kontakt_emails rows (email, email_type), in id order.
     *
     * @param list<array{0:string, 1:?string}> $rows
     */
    private function load(string $adresserEmail, array $rows): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::fail('pdo_sqlite is required for the SQLite fixture.');
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE adresser (id INTEGER, email TEXT)");
        $pdo->exec("CREATE TABLE kontakt_emails (id INTEGER PRIMARY KEY, konto_id INTEGER, email TEXT, email_type TEXT DEFAULT '')");
        $pdo->prepare('INSERT INTO adresser VALUES (?, ?)')->execute([self::CUSTOMER, $adresserEmail]);
        $insert = $pdo->prepare('INSERT INTO kontakt_emails (konto_id, email, email_type) VALUES (?, ?, ?)');
        foreach ($rows as [$email, $type]) {
            $insert->execute([self::CUSTOMER, $email, $type]);
        }
        $GLOBALS['kontaktEmailLookupPdo'] = $pdo;

        eval(<<<'PHP'
            function db_select($qtxt, $spor = '') { return $GLOBALS['kontaktEmailLookupPdo']->query($qtxt); }
            function db_fetch_array($q) { return $q ? $q->fetch(PDO::FETCH_ASSOC) : false; }
            function db_escape_string($s) { return str_replace("'", "''", (string)$s); }
            PHP);
        require __DIR__ . '/../../includes/stdFunc/getKontaktEmail.php';
    }

    /** @return array<string, array{0:string, 1:list<array{0:string, 1:?string}>, 2:string, 3:string}> */
    public static function singleLookups(): array
    {
        return [
            'the type asked for wins' => ['', [['hoved@kunde.test', 'hoved'], ['faktura@kunde.test', 'faktura']], 'faktura', 'faktura@kunde.test'],
            'an Ordre row first is not the invoice address' => ['', [['ordre@lager.test', 'ordre'], ['hoved@kunde.test', 'hoved']], 'faktura', 'hoved@kunde.test'],
            'a row without a type is the main e-mail' => ['', [['ordre@lager.test', 'ordre'], ['main@kunde.test', '']], 'faktura', 'main@kunde.test'],
            'a NULL type is the main e-mail' => ['', [['ordre@lager.test', 'ordre'], ['main@kunde.test', null]], 'faktura', 'main@kunde.test'],
            'only an Ordre row: the customer e-mail field' => ['kunde@kunde.test', [['ordre@lager.test', 'ordre']], 'faktura', 'kunde@kunde.test'],
            'only an Ordre row and no customer e-mail: none' => ['', [['ordre@lager.test', 'ordre']], 'faktura', ''],
            'only a Kontoudtog row, asked for Faktura: none' => ['', [['lager@lager.test', 'kontoudtog']], 'faktura', ''],
            'no rows: the customer e-mail field' => ['kunde@kunde.test', [], 'kontoudtog', 'kunde@kunde.test'],
            'no type asked: the main e-mail, not the first row' => ['', [['ordre@lager.test', 'ordre'], ['hoved@kunde.test', 'hoved']], '', 'hoved@kunde.test'],
            'no type asked and only an Ordre row: none' => ['', [['ordre@lager.test', 'ordre']], '', ''],
            'the type is matched without case or spaces' => ['', [['faktura@kunde.test', ' Faktura ']], 'faktura', 'faktura@kunde.test'],
        ];
    }

    /** @param list<array{0:string, 1:?string}> $rows */
    #[DataProvider('singleLookups')]
    public function test_getKontaktEmail(string $adresserEmail, array $rows, string $type, string $expected): void
    {
        $this->load($adresserEmail, $rows);
        $this->assertSame($expected, getKontaktEmail(self::CUSTOMER, $type));
    }

    /** @return array<string, array{0:string, 1:list<array{0:string, 1:?string}>, 2:string, 3:string}> */
    public static function allLookups(): array
    {
        return [
            'every row of the type' => ['', [['r1@kunde.test', 'rykker'], ['hoved@kunde.test', 'hoved'], ['r2@kunde.test', 'rykker']], 'rykker', 'r1@kunde.test;r2@kunde.test'],
            'no row of the type: the main e-mail, not the customer e-mail field' => ['gammel@kunde.test', [['ordre@lager.test', 'ordre'], ['hoved@kunde.test', 'hoved']], 'faktura', 'hoved@kunde.test'],
            'only an Ordre row: the customer e-mail field' => ['kunde@kunde.test', [['ordre@lager.test', 'ordre']], 'rykker', 'kunde@kunde.test'],
            'only an Ordre row and no customer e-mail: none' => ['', [['ordre@lager.test', 'ordre']], 'faktura', ''],
            'no type asked: every row, as before' => ['', [['ordre@lager.test', 'ordre'], ['hoved@kunde.test', 'hoved']], '', 'ordre@lager.test;hoved@kunde.test'],
        ];
    }

    /** @param list<array{0:string, 1:?string}> $rows */
    #[DataProvider('allLookups')]
    public function test_getAllKontaktEmails(string $adresserEmail, array $rows, string $type, string $expected): void
    {
        $this->load($adresserEmail, $rows);
        $this->assertSame($expected, getAllKontaktEmails(self::CUSTOMER, $type));
    }

    #[DataProvider('primaryTypes')]
    public function test_the_main_e_mail_types(?string $type, bool $primary): void
    {
        $this->load('', [['kunde@kunde.test', $type]]);
        $this->assertSame($primary, kontakt_email_is_primary($type));
        $this->assertSame($primary ? 'kunde@kunde.test' : '', kontakt_email_primary(self::CUSTOMER), 'the SQL condition agrees');
    }

    /** @return array<string, array{0:?string, 1:bool}> */
    public static function primaryTypes(): array
    {
        return [
            'hoved' => ['hoved', true], 'Hoved with spaces' => [' Hoved ', true], 'empty' => ['', true], 'NULL' => [null, true],
            'ordre' => ['ordre', false], 'faktura' => ['faktura', false], 'kontoudtog' => ['kontoudtog', false],
            'hoved between tabs' => ["\thoved\t", false],
        ];
    }
}
