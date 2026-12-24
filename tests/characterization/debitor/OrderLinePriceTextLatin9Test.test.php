<?php
// tests/characterization/debitor/OrderLinePriceTextLatin9Test.test.php
//
// SST-1243 on a LATIN9 installation: the alert for a new line price that is no number (debitor/ordre.php) keeps the
// æøå of its text and of what was typed. A class of its own, so its tenant and session have only seen LATIN9 pages:
// findtekst() caches a text per session, and OrderLinePriceTextTest's UTF-8 pages would have cached it as UTF-8.
//
// Driven as a user drives it, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1243 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OrderLinePriceTextLatin9Test extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        if ($this->items) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM batch_salg WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM reservation WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
        }
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        $this->items = $this->debtors = [];
    }

    /**
     * debitor/ordre.php on a LATIN9 installation: a GET of ordre.php?id=, or a POST of the order form to it.
     *
     * @param array<string, string> $post the form as the page drew it (UTF-8)
     * @return string what the page printed, as UTF-8
     */
    private function page(int $orderId, array $post = []): string
    {
        // A browser posts the form in the charset the page declares: ISO-8859-1 (Windows-1252) on a LATIN9 installation.
        $post = array_map(static fn(string $v): string => mb_convert_encoding($v, 'Windows-1252', 'UTF-8'), $post);
        $res = $this->runChildJson('run_debitor_order_page.php',
            ["id=$orderId", CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), 'debitor/ordre.php', 'LATIN9']);
        $this->assertStringNotContainsString('Fatal error', (string)$res['html'], "ordre.php?id=$orderId crashed");
        return (string)$res['html'];
    }

    public function test_the_alert_keeps_its_danish_letters(): void
    {
        $item = self::$fx->item(['salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $orderId = (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
        $form = PageForm::fields($this->page($orderId), 'ordre');

        $form['vare0'] = (string)$item['varenr'];
        $form['dkan0'] = '1';
        $form['pris0'] = '100,00 kr. «å»';
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $prices = self::rows('SELECT pris FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
        $this->assertSame([40.0], array_map(static fn(array $r): float => round((float)$r['pris'], 3), $prices),
            'the new line gets the item\'s price, not 0,00');
        preg_match_all('/alert\(("(?:[^"\\\\]|\\\\.)*")\)/', $html, $m);
        $this->assertSame(['Prisen på den nye linje er ikke et tal og er ikke gemt. Linjen får varens pris, som når feltet er tomt. Skriv kun tallet, fx 100,00. Du skrev: 100,00 kr. «å»'],
            array_map(static fn(string $js) => (string)json_decode($js), $m[1]), 'æøå in the text and in what was typed come through');
    }
}
