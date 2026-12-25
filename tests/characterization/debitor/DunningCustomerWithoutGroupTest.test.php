<?php
// tests/characterization/debitor/DunningCustomerWithoutGroupTest.test.php
//
// «Dan rykkere» (debitor/ny_rykker.php) reads the currency and language of the customer's debtor group. A customer
// without a debtor group (the account has no group, e.g. made by an import) made that lookup «kodenr = ''», a database
// error: Saldi showed its error box («Noget gik galt»; this runner has no web request, so db_select() prints
// «Uforudset hændelse») and sent an error mail. The dunning is made in DKK, as for a group without a currency.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1311 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningCustomerWithoutGroupTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;
    private const FFDAGE2 = 10;
    private const FFDAGE3 = 14;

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

    public function test_a_customer_without_a_debtor_group_is_dunned_in_dkk_without_a_database_error(): void
    {
        $debtor = self::$fx->debtor();
        self::rows('UPDATE adresser SET gruppe = NULL WHERE id = $1', [$debtor['id']]);
        $post = self::$fx->openPost($debtor, 640.00, self::FFDAGE1 + 5, '7701');

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()])['stdout'];

        $this->assertStringNotContainsString('Uforudset h', $out, 'no database error');
        $dunnings = self::rows(
            "SELECT o.id, o.art, o.valuta, o.valutakurs, string_agg(l.enhed, ',' ORDER BY l.posnr) AS posts
             FROM ordrer o LEFT JOIN ordrelinjer l ON l.ordre_id = o.id AND l.enhed IS NOT NULL AND l.enhed <> ''
             WHERE o.konto_id = $1 AND o.art LIKE 'R%' GROUP BY o.id, o.art, o.valuta, o.valutakurs ORDER BY o.id",
            [$debtor['id']]
        );
        $this->assertCount(1, $dunnings, 'the dunning is made');
        $this->assertSame('R1', $dunnings[0]['art']);
        $this->assertSame((string)$post, $dunnings[0]['posts']);
        $this->assertSame('DKK', $dunnings[0]['valuta']);
        $this->assertSame(100.0, (float)$dunnings[0]['valutakurs']);
    }
}
