<?php
// tests/characterization/sager/CaseCustomerDetailsSyncTest.test.php
//
// SST-1316: opening a case (sager/sager.php, vis_sag) copies the customer's name, address, postcode, town and account number
// from the customer (adresser) to the case (sager) when they differ. The copy wrote the HTML-escaped text, so a customer
// «Hansen & Søn» was stored on the case as «Hansen &amp; Søn» and «Kim's Vej 2» as «Kim&#039;s Vej 2». The stored text
// then never matched the customer again, so every visit wrote it once more, and pages that escape the case's name
// (the control form, the case list search) showed «&amp;» to the user and could not find the case by its real name.
//
// Pins: after the customer's details change, opening the case stores the customer's text as it is (all six fields), a
// second visit writes nothing, and the page shows the name escaped once; on a UTF-8 and on a LATIN9 installation, where
// text read from the database must not be re-encoded. Runs the page in a child process
// (support/run_sager_page.php) against the class's own tenant and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1316 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class CaseCustomerDetailsSyncTest extends CharacterizationTestCase
{
    /** @var list<array{0: string, 1: int}> rows this class created, removed in reverse order */
    private static array $made = [];
    private static ?string $oldAnsatId = null;
    private static ?string $oldRevisor = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        // the page writes sager.kontonr; the Stillads tenants have the column, a tenant made by includes/opretfunc.php does not
        self::rows("ALTER TABLE sager ADD COLUMN IF NOT EXISTS kontonr text");
        // a real login leaves online.revisor empty; the seeded session's false reads as the text 'f', which the pages take as an auditor (revisor) login
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $row = CharacterizationEnv::one($master, 'SELECT revisor FROM online WHERE session_id = $1', [CharacterizationEnv::sessionId()]);
            self::$oldRevisor = $row['revisor'] ?? null;
            CharacterizationEnv::rows($master, 'UPDATE online SET revisor = NULL WHERE session_id = $1', [CharacterizationEnv::sessionId()]);
        } finally {
            pg_close($master);
        }
        // the test user may open cases: its employee's group has the case right (grupper.box2, third character)
        $group = self::insert('grupper', ['art' => 'PRS', 'kodenr' => '934201', 'beskrivelse' => 'Sagsrettigheder', 'box2' => '1111111']);
        $employee = self::insert('ansatte', ['navn' => 'Chartest Ansat', 'konto_id' => 1, 'gruppe' => $group, 'startdate' => '2020-01-01', 'trainee' => '']);
        $user = self::one("SELECT id, ansat_id FROM brugere WHERE brugernavn = 'chartest'");
        if ($user === null) {
            throw new RuntimeException('the test tenant has no user chartest (made by the tenant installer)');
        }
        self::$oldAnsatId = $user['ansat_id'];
        self::rows("UPDATE brugere SET ansat_id = $1 WHERE id = $2", [$employee, $user['id']]);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            self::rows("UPDATE brugere SET ansat_id = $1 WHERE brugernavn = 'chartest'", [self::$oldAnsatId]);
            $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
            try {
                CharacterizationEnv::rows($master, 'UPDATE online SET revisor = $1 WHERE session_id = $2', [self::$oldRevisor, CharacterizationEnv::sessionId()]);
            } finally {
                pg_close($master);
            }
            foreach (array_reverse(self::$made) as [$table, $id]) {
                self::rows("DELETE FROM $table WHERE id = $1", [$id]);
            }
        }
        self::$made = [];
        parent::tearDownAfterClass();
    }

    /** Insert a row and remember it for tearDownAfterClass(); returns its id. */
    private static function insert(string $table, array $values): int
    {
        $cols = array_keys($values);
        $marks = array_map(static fn($i) => '$' . ($i + 1), array_keys($cols));
        $row = self::one(
            "INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', $marks) . ') RETURNING id',
            array_values($values)
        );
        self::$made[] = [$table, (int)$row['id']];
        return (int)$row['id'];
    }

    /** @return array{status: int|false, html: string, warnings: list<string>} */
    private function openCase(int $sag, int $konto, string $charset): array
    {
        $query = http_build_query(['funktion' => 'vis_sag', 'sag_id' => $sag, 'konto_id' => $konto]);
        return $this->runChildJson('run_sager_page.php', [$query, CharacterizationEnv::sessionId(), '', 'sager/sager.php', $charset]);
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string}> charset, customer name and how the page shows it (null: not compared) */
    public static function installations(): array
    {
        return [
            // a UTF-8 installation: an ampersand, an apostrophe and markup
            'UTF-8 installation' => ['', 'Hansen & Søn', 'Hansen &amp; Søn'],
            // a LATIN9 installation: «Ã©» is C3 A9 in LATIN9, which is also valid UTF-8 («é»), so it must not be re-encoded
            // the Sager pages declare UTF-8 also on a LATIN9 installation, so only the stored text is compared there
            'LATIN9 installation' => ['LATIN9', 'CafÃ© & Søn', null],
            // the whole name is valid UTF-8 here (the «ø» above makes it invalid, which hides a re-encoding)
            'LATIN9 installation, a name that is also valid UTF-8' => ['LATIN9', 'CafÃ©', null],
        ];
    }

    #[DataProvider('installations')]
    public function testOpeningTheCaseCopiesTheCustomersTextAsItIs(string $charset, string $name, ?string $shown): void
    {
        static $nr = 934201;
        $nr++;
        $customer = ['kontonr' => (string)$nr, 'firmanavn' => $name, 'addr1' => "Kim's Vej 2", 'addr2' => '<Bagdøren>', 'postnr' => '4000', 'bynavn' => 'Roskilde'];
        $konto = self::insert('adresser', $customer + ['art' => 'D']);
        // the case still has the customer's old address and account number, so opening it copies all six fields
        $sag = self::insert('sager', ['sagsnr' => $nr, 'konto_id' => $konto, 'kontonr' => '934200', 'firmanavn' => $name,
            'addr1' => 'Gammel Vej 1', 'addr2' => '', 'postnr' => '4000', 'bynavn' => 'Roskilde', 'status' => 'Tilbud', 'beskrivelse' => 'Facade']);
        $stored = static fn(): ?array => self::one("SELECT kontonr, firmanavn, addr1, addr2, postnr, bynavn, xmin::text AS version FROM sager WHERE id = $1", [$sag]);

        $first = $this->openCase($sag, $konto, $charset);
        $afterFirst = $stored();
        $second = $this->openCase($sag, $konto, $charset);
        $afterSecond = $stored();

        $version = $afterFirst['version'];
        unset($afterFirst['version'], $afterSecond['version']);
        $this->assertStringContainsString('Facade', $first['html'], 'the case is shown: ' . substr(strip_tags($first['html']), -300));
        $this->assertSame(
            ['after the first visit' => $customer, 'after the second visit' => $customer, 'the second visit writes nothing' => true],
            ['after the first visit' => $afterFirst, 'after the second visit' => $afterSecond, 'the second visit writes nothing' => $stored()['version'] === $version],
            'the case holds the customer\'s text as it is, not HTML-escaped or re-encoded, and a second visit leaves the row alone'
        );
        foreach ([$first, $second] as $result) {
            if ($shown !== null) {
                $this->assertStringContainsString($shown, $result['html'], 'the name is shown escaped once');
            }
            $this->assertStringNotContainsString('&amp;amp;', $result['html'], 'nothing is escaped twice');
            $this->assertStringNotContainsString('&amp;#039;', $result['html'], 'the apostrophe is not escaped twice');
        }
    }
}
