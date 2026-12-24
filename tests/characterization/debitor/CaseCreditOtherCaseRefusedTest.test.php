<?php
// tests/characterization/debitor/CaseCreditOtherCaseRefusedTest.test.php
//
// SST-1132 (review of PR #1523/#1524): a user admitted to debitor/ordre.php only through a case (the SST-967 exception,
// no Ordre right) opens an invoice of the case and presses Kredit. The form posts the credited order (kred_ord_id), and on
// Kredit that posted id wins over the page's own id; the credit note then gets that order's tilbudnr and nr. A crafted form
// could name an order of another case. The page must refuse such a request with 403 before it prints or writes anything:
// the open invoice keeps its header (also the fields an ordinary save would fill with defaults), the other case's order is
// untouched, and no credit note, order line or setting is added.
//
// The page runs whole in a child process (support/run_debitor_order_page.php) with the test session, as a browser would
// call it: the form is the one the page draws, posted back with the Kredit button. Made-up data only.
// The session is made a user's session as index/login.php writes it (online.revisor not set): the seeded session's
// revisor = false reads as 't'/'f' text in PHP and would make it an auditor session, which never reads the user's rights.
//
// History:
// 20261224 CL/MMR SST-1132 Created (Codex round 6: the refusal must come before the page's first output and first write).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class CaseCreditOtherCaseRefusedTest extends CharacterizationTestCase
{
    /** debitor/ordre.php: $modulnr, the Ordre right's place in brugere.rettigheder. */
    private const ORDRE_RIGHT = 5;

    /** @var array{id:int, kontonr:string} */
    private static array $debtor;
    /** @var array<string, mixed> */
    private static array $item;
    private static int $caseA = 0;
    private static int $caseB = 0;
    /** @var array{rettigheder: ?string, ansat_id: ?string} the test user's brugere row before the class changed it */
    private static array $user = array('rettigheder' => null, 'ansat_id' => null);

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$debtor = self::$fx->debtor(array('firmanavn' => 'Opdigtet Sagskunde ApS'));
        self::$item = self::$fx->item();
        foreach (array('caseA' => 'SST1132-A', 'caseB' => 'SST1132-B') as $prop => $sagsnr) {
            self::${$prop} = (int) self::one(
                "INSERT INTO sager (konto_id, firmanavn, beskrivelse, sagsnr, status) VALUES ($1, 'Opdigtet Sagskunde ApS', 'Opdigtet sag', $2, 'Ordre') RETURNING id",
                array(self::$debtor['id'], $sagsnr)
            )['id'];
        }
        $row = self::one("SELECT rettigheder, ansat_id FROM brugere WHERE brugernavn = 'chartest'");
        self::assertNotNull($row, 'the test session has a brugere row');
        self::$user = array('rettigheder' => $row['rettigheder'], 'ansat_id' => $row['ansat_id']);
        self::session(null);
    }

    /** Sets the test session's online.revisor in the master database (null: a user's session, as index/login.php writes it). */
    private static function session(?bool $revisor): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            CharacterizationEnv::rows($master, 'UPDATE online SET revisor = $1 WHERE session_id = $2',
                array($revisor === null ? null : ($revisor ? 't' : 'f'), CharacterizationEnv::sessionId()));
        } finally {
            pg_close($master);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            self::rows("UPDATE brugere SET rettigheder = $1, ansat_id = $2 WHERE brugernavn = 'chartest'", array(self::$user['rettigheder'], self::$user['ansat_id']));
            self::session(false);
        }
        parent::tearDownAfterClass();
    }

    /** The test user holds only the craft right of the Sager module (sag_rettigheder[2]), not the Ordre right. */
    private static function caseOnlyUser(): void
    {
        $group = (int) self::one("INSERT INTO grupper (beskrivelse, art, kodenr, box2) VALUES ('Opdigtet sagsgruppe', 'SST1132', '1', '0010000000') RETURNING id")['id'];
        $employee = (int) self::one("INSERT INTO ansatte (navn, gruppe) VALUES ('Opdigtet Håndværker', $1) RETURNING id", array($group))['id'];
        $rights = str_repeat('1', 16);
        $rights[self::ORDRE_RIGHT] = '0';
        self::rows("UPDATE brugere SET rettigheder = $1, ansat_id = $2 WHERE brugernavn = 'chartest'", array($rights, $employee));
    }

    /** The test user with every right again, as before the class. */
    private static function ordreRightUser(): void
    {
        self::rows("UPDATE brugere SET rettigheder = $1, ansat_id = $2 WHERE brugernavn = 'chartest'", array(self::$user['rettigheder'], self::$user['ansat_id']));
    }

    /**
     * An invoiced order of case $case with quote number $tilbudnr and number $nr. Its header fields that a save fills
     * with defaults are NULL, so any write to it shows.
     */
    private static function invoice(int $case, int $tilbudnr, int $nr): int
    {
        $id = self::$fx->order(self::$debtor, array(array('item' => self::$item, 'antal' => 2, 'pris' => 50)), array('status' => 3, 'firmanavn' => 'Opdigtet Sagskunde ApS'))['id'];
        self::rows(
            "UPDATE ordrer SET sag_id = $2, tilbudnr = $3, nr = $4, datotid = '1764590400', fakturanr = $5, fakturadate = CURRENT_DATE,
                sprog = NULL, udskriv_til = NULL, email = NULL, mail_fakt = NULL, ean = NULL, pbs = NULL, mail_bilag = NULL, phone = NULL
             WHERE id = $1",
            array($id, $case, $tilbudnr, $nr, (string) (900000 + $id))
        );
        return $id;
    }

    /** @return array{status: int, html: string, warnings: list<string>} */
    private function page(string $query, string $body = ''): array
    {
        return $this->runChildJson('run_debitor_order_page.php', array($query, CharacterizationEnv::sessionId(), $body));
    }

    /**
     * Opens order $order through case $case and posts its form back with the button $button, kred_ord_id set to $credited
     * when given.
     *
     * @return array{status: int, html: string, warnings: list<string>}
     */
    private function press(int $order, int $case, string $button, ?int $credited = null): array
    {
        $query = "id=$order&sag_id=$case";
        $opened = $this->page($query);
        $this->assertNotSame(403, $opened['status'], 'the order opens through its case (the CLI runner reports false when the page sets no status)');
        $fields = PageForm::fields($opened['html'], 'ordre');
        $this->assertArrayHasKey('kred_ord_id', $fields, 'the form carries kred_ord_id');
        if ($credited !== null) {
            $fields['kred_ord_id'] = (string) $credited;
        }
        $fields['b_submit'] = $button;
        return $this->page($query, http_build_query($fields));
    }

    /** @return array<string, mixed> what a request could change: both orders, all orders, lines and settings */
    private static function snapshot(int ...$orders): array
    {
        $out = array();
        foreach ($orders as $id) {
            $out["order $id"] = self::one('SELECT * FROM ordrer WHERE id = $1', array($id));
        }
        $out['ordrer'] = self::rows('SELECT id, art, status, sag_id, kred_ord_id FROM ordrer ORDER BY id');
        $out['ordrelinjer'] = self::rows('SELECT * FROM ordrelinjer ORDER BY id');
        $out['settings'] = self::rows('SELECT * FROM settings ORDER BY id');
        return $out;
    }

    /** @return list<array<string, mixed>> the credit notes of order $invoice */
    private static function creditNotes(int $invoice): array
    {
        return self::rows("SELECT id, sag_id, tilbudnr, nr, kred_ord_id FROM ordrer WHERE art = 'DK' AND kred_ord_id = $1", array($invoice));
    }

    public function test_kredit_naming_an_order_of_another_case_is_refused_before_anything_is_printed_or_written(): void
    {
        self::caseOnlyUser();
        $own = self::invoice(self::$caseA, 21, 3);
        $foreign = self::invoice(self::$caseB, 55, 9);
        $this->page("id=$own&sag_id=" . self::$caseA); // a first visit may store the page's own settings; the snapshot is taken after it
        $before = self::snapshot($own, $foreign);

        $result = $this->press($own, self::$caseA, 'Kredit', $foreign);

        $this->assertSame(403, $result['status'], 'refused');
        $this->assertSame($before, self::snapshot($own, $foreign), 'the open invoice, the other case\'s order, orders, lines and settings are as before');
        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($result['html']), 'nothing of the page was printed before the refusal: ' . substr($result['html'], 0, 300));
        $this->assertStringContainsString('<title>403</title>', $result['html']);
        $this->assertSame(array(), self::creditNotes($foreign));
    }

    public function test_kredit_of_an_invoice_of_the_admitted_case_still_makes_the_credit_note(): void
    {
        self::caseOnlyUser();
        foreach (array(null, 'explicit') as $posted) {
            $own = self::invoice(self::$caseA, 21, 3);

            $result = $this->press($own, self::$caseA, 'Kredit', $posted === null ? null : $own);

            $this->assertNotSame(403, $result['status'], 'not refused: ' . substr($result['html'], 0, 300));
            $notes = self::creditNotes($own);
            $this->assertCount(1, $notes, 'one credit note of the invoice');
            $this->assertSame(array((string) self::$caseA, '21', '3'), array((string) $notes[0]['sag_id'], (string) $notes[0]['tilbudnr'], (string) $notes[0]['nr']));
        }
    }

    public function test_a_plain_save_and_a_user_with_the_ordre_right_do_not_check_the_posted_credited_order(): void
    {
        self::caseOnlyUser();
        $own = self::invoice(self::$caseA, 21, 3);
        $foreign = self::invoice(self::$caseB, 55, 9);
        $this->press($own, self::$caseA, 'Kredit');
        $note = (int) self::creditNotes($own)[0]['id'];

        $saved = $this->press($note, self::$caseA, 'Gem', $foreign);
        $this->assertNotSame(403, $saved['status'], 'a plain save of the credit note does not use the posted value: unchanged');

        self::ordreRightUser();
        $other = self::invoice(self::$caseA, 22, 4);
        $credited = $this->press($other, self::$caseA, 'Kredit', $foreign);
        $this->assertNotSame(403, $credited['status'], 'a user with the Ordre right is not admitted through the case: unchanged');
    }
}
