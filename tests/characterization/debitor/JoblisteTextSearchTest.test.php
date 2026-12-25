<?php
// tests/characterization/debitor/JoblisteTextSearchTest.test.php
//
// SST-1323: the text fields of the job list's search row (debitor/jobliste.php, «Opgaveliste»: Kunde, Telefon and the
// job card fields Felt 1, 3 and 7) were passed to udvaelg() as field type 'TEKST', which udvaelg() does not know. Only
// the start of the stored text matched (db_select() turns like into ilike, so case already did not matter): a word
// inside the name was never found, «*» did not work although the help text of Felt 1, 3 and 7 offers it, and a comma or
// semicolon made the text a range («Byg, Nord» searched from «byg» to « nord»).
// The list's lock check also read $r[hvem] without quotes, an undefined constant on PHP 8, so a job card the user had
// opened within the last hour stopped the list at that row; with the wider search that could hide rows found before.
//
// Pins: each text field is searched as text (field type TEXT): any case, part of the text, «*» as wildcard, and a
// comma kept as part of the text; the list shows every row, the user's own recent job card as a link and another
// user's as locked. Runs the page in a child process (support/run_debitor_list_page.php) against the class's own tenant
// and skips cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1323 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class JoblisteTextSearchTest extends CharacterizationTestCase
{
    /** @var list<int> the job cards this class made */
    private static array $made = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        $cards = [
            ['firmanavn' => 'Hansen & Søn ApS', 'tlf' => '12345678', 'felt_2' => 'Tagrende', 'felt_4' => 'Nordside', 'felt_8' => 'Lift'],
            ['firmanavn' => 'Byg, Nord ApS', 'tlf' => '87654321', 'felt_2' => 'Facade', 'felt_4' => 'Sydside', 'felt_8' => 'Kran'],
        ];
        foreach ($cards as $card) {
            $row = self::one('INSERT INTO jobkort (firmanavn, tlf, felt_2, felt_4, felt_8, postnr, tidspkt, hvem) VALUES ($1, $2, $3, $4, $5, $6, $7, $8) RETURNING id',
                [$card['firmanavn'], $card['tlf'], $card['felt_2'], $card['felt_4'], $card['felt_8'], '4000', '0', '']);
            self::$made[] = (int)$row['id'];
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            foreach (self::$made as $id) {
                self::rows('DELETE FROM jobkort WHERE id = $1', [$id]);
            }
        }
        self::$made = [];
        parent::tearDownAfterClass();
    }

    /** @return array<string, string> the company names the job list shows for the search, each as 'link' or 'locked' */
    private function listed(string $field, string $text): array
    {
        $res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_debitor_list_page.php',
            [CharacterizationEnv::sessionId(), 'debitor/jobliste.php', http_build_query([$field => $text])]);
        $this->assertSame(0, $res['exit'], 'the page runs to the end: ' . substr($res['stderr'], -600));
        $this->assertStringNotContainsString('Fatal', $res['stderr'], 'no fatal error');
        $this->assertStringNotContainsString('Uforudset hændelse', substr($res['stdout'], -4000), 'no database error');
        preg_match_all('#<td[^>]*>\s*(<a href=jobkort\.php\?tjek=\d+[^>]*>|<span title= \'job er l&aring;st af [^\']*\'>)[^<]*</(?:a|span)><br></td><td>([^<]*)<br></td>#', $res['stdout'], $m, PREG_SET_ORDER);
        $rows = [];
        foreach ($m as $row) {
            $rows[$row[2]] = str_starts_with($row[1], '<a ') ? 'link' : 'locked';
        }
        ksort($rows);
        return $rows;
    }

    /** @return list<string> the company names the job list shows for the search */
    private function search(string $field, string $text): array
    {
        return array_keys($this->listed($field, $text));
    }

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    public static function searches(): array
    {
        return [
            'name in lower case' => ['felt02', 'hansen', ['Hansen & Søn ApS']],
            'a word inside the name' => ['felt02', 'Søn', ['Hansen & Søn ApS']],
            'a wildcard' => ['felt02', '*nord*', ['Byg, Nord ApS']],
            'a name with a comma' => ['felt02', 'Byg, Nord', ['Byg, Nord ApS']],
            'part of the phone number' => ['felt04', '5678', ['Hansen & Søn ApS']],
            'job card field 2 in lower case' => ['felt05', 'facade', ['Byg, Nord ApS']],
            'job card field 4, a part' => ['felt06', 'side', ['Byg, Nord ApS', 'Hansen & Søn ApS']],
            'job card field 8 in lower case' => ['felt07', 'kran', ['Byg, Nord ApS']],
        ];
    }

    #[DataProvider('searches')]
    public function testTheTextFieldsSearchAsText(string $field, string $text, array $expected): void
    {
        $this->assertSame($expected, $this->search($field, $text));
    }

    public function testEveryFoundRowIsListedWithItsLock(): void
    {
        $made = [];
        // a job card the user opened just now (a link for them) and one another user opened just now (locked)
        foreach ([['Sønderby Byg', 'chartest'], ['Søndergaard', 'anden']] as [$name, $who]) {
            $made[] = (int)self::one('INSERT INTO jobkort (firmanavn, tlf, postnr, tidspkt, hvem) VALUES ($1, $2, $3, $4, $5) RETURNING id',
                [$name, '11223344', '4000', (string)time(), $who])['id'];
        }
        try {
            $this->assertSame(
                ['Hansen & Søn ApS' => 'link', 'Sønderby Byg' => 'link', 'Søndergaard' => 'locked'],
                $this->listed('felt02', 'Søn'),
                'every job card with «Søn» is listed: the user\'s own recent one as a link, another user\'s as locked'
            );
        } finally {
            foreach ($made as $id) {
                self::rows('DELETE FROM jobkort WHERE id = $1', [$id]);
            }
        }
    }
}
