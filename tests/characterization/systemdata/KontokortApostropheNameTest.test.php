<?php
// tests/characterization/systemdata/KontokortApostropheNameTest.test.php
//
// The account card (systemdata/kontokort.php): Gem with an apostrophe in Kontonavn.
//
// The card escaped its text fields with addslashes(). PostgreSQL reads a backslash in an ordinary string literally
// (standard_conforming_strings, on by default), so the apostrophe in "Peter\'s" still ended the string: Gem on a new
// account or on a renamed one showed "Uforudset hændelse" and nothing was saved. The save (saveAccountCard(),
// systemdata/chartOfAccountIncludes/accountSave.php) now escapes with db_escape_string(), the escape of the connected
// database, and a refused save draws the form again with the name as it was typed. The name is stored with its
// backslashes doubled, as addslashes() stored it on PostgreSQL, because the card shows it through stripslashes().
//
// Pins: a new account and a renamed account are saved with an apostrophe (and a double quote and an ampersand) in
// the name exactly as typed, and the card shows that name again; a refused save (number taken) shows the name as
// typed, without a backslash or a doubled apostrophe, and creates nothing; a backslash (one, two, next to quotes)
// survives create, reopen and an unchanged Gem, also on an account stored by the old code; a normal Gem raises no
// warning from the save.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1268 Created.
// 20261225 CL/MMR SST-1268 Backslashes, an account stored by the old code, and no warnings from the save (Codex round 1).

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

    /** The name the card shows in Kontonavn, decoded as the browser posts it back. */
    private function shownName(string $id): string
    {
        $card = $this->page('id=' . $id);
        $this->assertSame(1, preg_match('/name=beskrivelse value="([^"]*)"/', $card['html'], $m), 'the card shows Kontonavn');
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }

    /** @return array<string, array{string}> */
    public static function backslashNames(): array
    {
        return [
            'one backslash' => ['Nord\\Syd'],
            'two backslashes' => ['Nord\\\\Syd'],
            'backslash, apostrophe and quotes' => ['A\\\'B "C" \\'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backslashNames')]
    public function test_a_backslash_survives_create_reopen_and_an_unchanged_save(string $typed): void
    {
        $kontonr = $this->nextNumber();
        $name = Fixtures::TAG . ' ' . $typed;

        $out = $this->save('', $kontonr, $name);

        $this->assertStringNotContainsString('Uforudset h', $out['html'], 'no database error');
        $row = self::one('SELECT id, beskrivelse FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$kontonr, self::$regnaar]);
        $this->assertSame(str_replace('\\', '\\\\', $name), $row['beskrivelse'], 'stored with its backslashes doubled, as addslashes() stored it');
        $this->assertSame($name, $this->shownName((string)$row['id']), 'the card shows the name as typed');

        $this->save((string)$row['id'], $kontonr, $this->shownName((string)$row['id'])); // Gem without changing anything

        $this->assertSame($row['beskrivelse'], self::one('SELECT beskrivelse FROM kontoplan WHERE id = $1', [$row['id']])['beskrivelse'], 'an unchanged Gem keeps it');
        $this->assertSame($name, $this->shownName((string)$row['id']));
    }

    public function test_an_account_stored_by_the_old_code_keeps_its_backslash(): void
    {
        $kontonr = $this->nextNumber();
        $this->save('', $kontonr, Fixtures::TAG . ' old');
        $id = (string)self::one('SELECT id FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [$kontonr, self::$regnaar])['id'];
        $stored = Fixtures::TAG . ' Gl\\\\Syd'; // what addslashes() wrote on PostgreSQL for "Gl\Syd"
        self::rows('UPDATE kontoplan SET beskrivelse = $1 WHERE id = $2', [$stored, $id]);

        $this->assertSame(Fixtures::TAG . ' Gl\\Syd', $this->shownName($id));
        $this->save($id, $kontonr, $this->shownName($id));
        $this->assertSame($stored, self::one('SELECT beskrivelse FROM kontoplan WHERE id = $1', [$id])['beskrivelse']);
    }

    public function test_a_normal_save_raises_no_warning_from_the_save(): void
    {
        $out = $this->save('', $this->nextNumber(), Fixtures::TAG . ' plain warnings');

        $own = array_values(array_filter(
            $out['warnings'],
            // the save's own fields; the page's legacy reads before it (GET id, includes/online.php) are not part of the save
            static fn(string $w): bool => str_contains($w, 'accountSave.php') || str_contains($w, 'addslashes')
                || (str_starts_with($w, 'includes/db_query.php:') && str_contains($w, 'Passing null'))
        ));
        $this->assertSame([], $own);
    }
}
