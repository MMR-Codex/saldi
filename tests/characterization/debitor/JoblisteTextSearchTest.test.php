<?php
// tests/characterization/debitor/JoblisteTextSearchTest.test.php
//
// SST-1323: the text fields of the job list's search row (debitor/jobliste.php: Firmanavn, Telefon and the three
// job card fields) were passed to udvaelg() as field type 'TEKST', which udvaelg() does not know. It was searched like a
// number: the typed text in lower case had to match the start of the stored text exactly, so «hansen» did not find
// «Hansen & Søn ApS», a word inside the name was never found, «*» did not work although the field's help text offers it,
// and a comma or semicolon made the text a range («Byg, Nord» searched from «byg» to « nord»).
//
// Pins: each text field is searched as text (field type TEXT): any case, part of the text, «*» as wildcard, and a
// comma kept as part of the text. Runs the page in a child process (support/run_debitor_list_page.php) against the
// class's own tenant and skips cleanly when the database stack is not reachable.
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

    /** @return list<string> the company names the job list shows for the search */
    private function search(string $field, string $text): array
    {
        $res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_debitor_list_page.php',
            [CharacterizationEnv::sessionId(), 'debitor/jobliste.php', http_build_query([$field => $text])]);
        $this->assertStringNotContainsString('Uforudset hændelse', substr($res['stdout'], -4000), 'no database error');
        preg_match_all('#jobkort\.php\?tjek=\d+[^>]*>[^<]*</a><br></td><td>([^<]*)<br></td>#', $res['stdout'], $m);
        $names = $m[1];
        sort($names);
        return $names;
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
}
