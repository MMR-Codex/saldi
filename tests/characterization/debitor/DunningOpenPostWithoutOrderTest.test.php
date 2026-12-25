<?php
// tests/characterization/debitor/DunningOpenPostWithoutOrderTest.test.php
//
// A new dunning (debitor/ny_rykker.php) skips an open post that is the fee of a reminder that is not paid yet: it
// looks the post's refnr up among the reminders. An open post without refnr made that lookup «id = ''», a database
// error: Saldi showed its error box («Noget gik galt»; this runner has no web request, so db_select() prints
// «Uforudset hændelse») and sent an error mail.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1297 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningOpenPostWithoutOrderTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FFDAGE2 = 10;
    private const FFDAGE3 = 14;

    private static int $faktnrSeq = 7600;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::useAppTimezone();
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreTimezone();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::rows("DELETE FROM ordrelinjer WHERE ordre_id IN (SELECT id FROM ordrer WHERE art LIKE 'R%')");
        self::rows("DELETE FROM ordrer WHERE art LIKE 'R%'");
        self::rows("DELETE FROM openpost");
        self::$fx->dunningConfig(self::FFDAGE1, self::FFDAGE2, self::FFDAGE3);
    }

    private function runDunning(): string
    {
        return self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];
    }

    /** @return list<array<string,string>> the customer's dunnings with the open post ids on their lines */
    private function dunningsFor(array $debtor): array
    {
        return self::rows(
            "SELECT o.id, o.art, string_agg(l.enhed, ',' ORDER BY l.posnr) AS posts
             FROM ordrer o LEFT JOIN ordrelinjer l ON l.ordre_id = o.id AND l.enhed IS NOT NULL AND l.enhed <> ''
             WHERE o.konto_id = $1 AND o.art LIKE 'R%' GROUP BY o.id, o.art ORDER BY o.id",
            [$debtor['id']]
        );
    }

    public function test_an_open_post_without_refnr_is_dunned_without_a_database_error(): void
    {
        $debtor = self::$fx->debtor();
        $post = self::$fx->openPost($debtor, 720.00, self::FFDAGE1 + 5, (string)(++self::$faktnrSeq));
        $this->assertNull(self::one('SELECT refnr FROM openpost WHERE id = $1', [$post])['refnr'], 'precondition: no refnr');

        $out = $this->runDunning();

        $dunnings = $this->dunningsFor($debtor);
        $this->assertCount(1, $dunnings, 'the dunning is made');
        $this->assertSame((string)$post, $dunnings[0]['posts']);
        $this->assertStringNotContainsString('Uforudset h', $out, 'no database error');
    }

    public function test_the_fee_of_an_unpaid_reminder_is_not_dunned_again(): void
    {
        $debtor = self::$fx->debtor();
        $reminder = self::one(
            "INSERT INTO ordrer (ordrenr, konto_id, kontonr, firmanavn, art, ordredate, fakturadate, status, betalt, valuta, valutakurs)
             VALUES (9701, $1, $2, 'Rykker', 'R1', CURRENT_DATE, CURRENT_DATE, 3, '-', 'DKK', 100) RETURNING id",
            [$debtor['id'], $debtor['kontonr']]
        );
        $fee = self::$fx->openPost($debtor, 100.00, self::FFDAGE1 + 5, (string)(++self::$faktnrSeq));
        self::rows('UPDATE openpost SET refnr = $1 WHERE id = $2', [(int)$reminder['id'], $fee]);
        $invoice = self::$fx->openPost($debtor, 300.00, self::FFDAGE1 + 5, (string)(++self::$faktnrSeq));
        self::rows('UPDATE openpost SET refnr = 0 WHERE id = $1', [$invoice]);

        $out = $this->runDunning();

        $this->assertStringNotContainsString('Uforudset h', $out);
        $dunnings = $this->dunningsFor($debtor);
        $this->assertCount(2, $dunnings, 'the standing reminder and one new');
        $this->assertSame((string)$invoice, $dunnings[1]['posts'], 'only the invoice, not the fee of the unpaid reminder');
    }
}
