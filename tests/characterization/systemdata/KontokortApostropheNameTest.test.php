<?php
// tests/characterization/systemdata/KontokortApostropheNameTest.test.php
//
// The account card (systemdata/kontokort.php): Gem with an apostrophe in Kontonavn.
//
// The card escaped its text fields with addslashes(). PostgreSQL reads a backslash in an ordinary string literally
// (standard_conforming_strings, on by default), so the apostrophe in "Peter\'s" still ended the string: Gem on a new
// account or on a renamed one showed "Uforudset hændelse" and nothing was saved. The fields are now escaped with
// db_escape_string(), the escape of the connected database, and a refused save draws the form again with the name
// as it was typed.
//
// Pins: a new account and a renamed account are saved with an apostrophe (and a double quote and an ampersand) in
// the name exactly as typed, and the card shows that name again; a refused save (number taken) shows the name as
// typed, without a backslash or a doubled apostrophe, and creates nothing.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1268 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KontokortApostropheNameTest extends CharacterizationTestCase
{
    /** The test accounts' numbers share this prefix. */
    private const PREFIX = '97300';

    private static int $seq = 0;

    protected function tearDown(): void
    {
        self::rows("DELETE FROM kontoplan WHERE kontonr::text LIKE '" . self::PREFIX . "%'");
    }

    /** @return array{status:int, html:string, warnings:list<string>} */
    private function page(string $query, string $body = ''): array
    {
        return $this->runChildJson('run_chart_of_accounts_page.php', ['kontokort.php', $query, $body, CharacterizationEnv::sessionId()]);
    }

    /** Gem on the card, as the form posts it. */
    private function save(string $id, string $kontonr, string $name): array
    {
        return $this->page('', http_build_query([
            'id' => $id, 'valuta' => '', 'saldo' => '', 'kontonr' => $kontonr, 'map_to' => '0',
            'beskrivelse' => $name, 'kontotype' => 'D', 'moms' => '', 'genvej' => '', 'gem' => 'Gem',
        ]));
    }

    private function nextNumber(): string
    {
        return self::PREFIX . ++self::$seq;
    }

    public function test_a_new_account_is_saved_with_an_apostrophe_in_the_name(): void
    {
        $kontonr = $this->nextNumber();
        $name = Fixtures::TAG . " Lån fra Peter's ApS";

        $out = $this->save('', $kontonr, $name);

        $this->assertStringNotContainsString('Uforudset h', $out['html'], 'no database error');
        $row = self::one('SELECT id, beskrivelse FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$kontonr, self::$regnaar]);
        $this->assertNotNull($row, 'the account is created');
        $this->assertSame($name, $row['beskrivelse']);

        $card = $this->page('id=' . $row['id']);
        $this->assertStringContainsString('name=beskrivelse value="' . htmlentities($name, ENT_COMPAT, 'UTF-8') . '"', $card['html'], 'the card shows the name');
    }

    public function test_a_renamed_account_keeps_apostrophe_quote_and_ampersand(): void
    {
        $kontonr = $this->nextNumber();
        $this->save('', $kontonr, Fixtures::TAG . ' plain');
        $id = (string)self::one('SELECT id FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$kontonr, self::$regnaar])['id'];
        $name = Fixtures::TAG . ' Kasse "A" & Peter\'s';

        $out = $this->save($id, $kontonr, $name);

        $this->assertStringNotContainsString('Uforudset h', $out['html'], 'no database error');
        $this->assertSame($name, self::one('SELECT beskrivelse FROM kontoplan WHERE id = $1', [$id])['beskrivelse']);
    }

    public function test_a_refused_save_shows_the_name_as_typed(): void
    {
        $kontonr = $this->nextNumber();
        $this->save('', $kontonr, Fixtures::TAG . ' taken');
        $name = Fixtures::TAG . " Peter's konto";

        $out = $this->save('', $kontonr, $name); // the number is taken

        $this->assertStringContainsString('Der findes allerede en konto med nr: ' . $kontonr, $out['html'], 'the refusal');
        $this->assertStringContainsString('name=beskrivelse value="' . Fixtures::TAG . ' Peter\'s konto"', $out['html'], 'the form keeps the name as typed');
        $this->assertSame(
            0,
            (int)self::one('SELECT count(*) AS n FROM kontoplan WHERE beskrivelse LIKE $1', ['%Peter%s konto'])['n'],
            'nothing is created'
        );
    }
}
