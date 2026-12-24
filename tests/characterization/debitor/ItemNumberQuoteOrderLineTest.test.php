<?php
// tests/characterization/debitor/ItemNumberQuoteOrderLineTest.test.php
//
// SST-1063: an item whose number holds a quote, a backslash or æøå (e.g. ABC'1) is added to a sales order on
// debitor/ordre.php, typed into the new line's Varenr field or picked in the item lookup (ordre.php?vare_id=).
//
// Typed, the page escaped the number when it read the form and opret_ordrelinje() escaped it again, so the line
// lookup searched for ABC''1, found nothing and Gem added no line. Picked, the page put the raw number into an SQL
// query of its own (a syntax error) and into the field's value="..." (a double quote cut it off).
// The contract is now: opret_ordrelinje() gets the raw number and escapes it once itself.
//
// Each case is driven as a user drives it, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261217 CL/MMR SST-1063 Created.
// 20261223 CL/MMR SST-1063 Review: the alert tests compare the whole message, on a UTF-8 and on a LATIN9 installation.
//                 One of them is opret_ordrelinje()'s own UTF-8 text «Der kan ikke tilføjes linjer i en bogført ordre».

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ItemNumberQuoteOrderLineTest extends CharacterizationTestCase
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
        self::rows('DROP TRIGGER IF EXISTS sst1063_post_order ON ordrelinjer');
        self::rows('DROP FUNCTION IF EXISTS sst1063_post_order()');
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

    /** @return array<string, array{string}> item numbers a user can type, each with a character SQL or HTML quotes */
    public static function itemNumbers(): array
    {
        return [
            'apostrophe'          => ["SST1063'1"],
            'double quote'        => ['SST1063"2'],
            'backslash'           => ['SST1063\\3'],
            'apostrophe and æøå'  => ["Æble'ø-å4"],
            'plain, as before'    => ['SST1063PLAIN5'],
        ];
    }

    /** @return array{id:int, varenr:string} an item with this number, in the tenant's encoding */
    private function item(string $varenr): array
    {
        $item = self::$fx->item(['varenr' => self::stored($varenr), 'salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        return ['id' => (int)$item['id'], 'varenr' => self::stored($varenr)];
    }

    /** The text as the tenant stores and the browser posts it: UTF-8, or Windows-1252 in a LATIN9 regnskab. */
    private static function stored(string $text): string
    {
        $encoding = self::one('SELECT pg_encoding_to_char(encoding) AS e FROM pg_database WHERE datname = current_database()');
        return ($encoding['e'] ?? 'UTF8') === 'UTF8' ? $text : mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    /** @return int ordrer.id of a new open order without lines */
    private function emptyOrder(): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        return (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
    }

    /**
     * debitor/ordre.php: a GET of this query, or a POST of the order form to ordre.php?id=.
     *
     * @param array<string, string> $post the form as the page drew it (UTF-8)
     * @param string $encode the installation's charset ('' = the stack's own, UTF8; 'LATIN9')
     * @return array{html:string, warnings:list<string>}
     */
    private function page(string $query, array $post = [], string $encode = ''): array
    {
        if ($encode !== '') {
            // A browser posts the form in the charset the page declares: ISO-8859-1 (Windows-1252) on a LATIN9 installation.
            $post = array_map(static fn(string $v): string => mb_convert_encoding($v, 'Windows-1252', 'UTF-8'), $post);
        }
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), 'debitor/ordre.php', $encode]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => $res['warnings'] ?? []];
    }

    /** @return list<array{vare_id:string, varenr:string, antal:string}> the order's item lines */
    private static function lines(int $orderId): array
    {
        return self::rows('SELECT vare_id, varenr, antal::float8 AS antal FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0 ORDER BY id', [$orderId]);
    }

    /** The SQL errors the request ran into, as db_select()/db_modify() report them on the page. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false || stripos($w, 'syntax') !== false);
        if (preg_match_all('/(syntax error[^<"\n]*|unterminated quoted string[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return array_values($errors);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_an_item_number_typed_into_the_new_line_adds_the_line(string $varenr): void
    {
        $item = $this->item($varenr);
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page("id=$orderId")['html'], 'ordre');

        $form['vare0'] = $item['varenr'];
        $form['dkan0'] = '2';
        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $item['varenr'], 'antal' => '2']],
            self::lines($orderId), 'Gem adds the item as one line, with its number stored as it is');

        $form = PageForm::fields($saved['html'], 'ordre');
        $form['save'] = 'Gem';
        $again = $this->page("id=$orderId", $form);
        $this->assertSame([], self::sqlErrors($again), 'a second Gem runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $item['varenr'], 'antal' => '2']],
            self::lines($orderId), 'a second Gem keeps the line as it is');

        $form = PageForm::fields($again['html'], 'ordre');
        $this->assertArrayHasKey('dkan1', $form, 'the line shows its Antal field');
        $form['dkan1'] = '3';
        $form['save'] = 'Gem';
        $this->assertSame([], self::sqlErrors($this->page("id=$orderId", $form)), 'changing Antal runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $item['varenr'], 'antal' => '3']],
            self::lines($orderId), 'changing Antal changes the line, not its item');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_an_item_picked_in_the_lookup_is_shown_and_saved_as_a_line(string $varenr): void
    {
        $item = $this->item($varenr);
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}");
        $this->assertSame([], self::sqlErrors($picked), 'opening the order with the picked item runs no broken SQL');
        $form = PageForm::fields($picked['html'], 'ordre');
        $this->assertSame($item['varenr'], $form['vare0'] ?? '', 'the new line shows the picked item number as it is');

        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);

        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $item['varenr'], 'antal' => '1']],
            self::lines($orderId), 'Gem adds the picked item as one line');
    }

    /** @return array<string, array{0:string, 1:string}> an item number with a quote or æøå, on each installation charset */
    public static function alertCases(): array
    {
        return [
            'apostrophe, UTF-8 installation'  => ["SST1063'GRP", ''],
            'æøå, UTF-8 installation'         => ["Æble'GRP-ø", ''],
            'apostrophe, LATIN9 installation' => ["SST1063'GRP", 'LATIN9'],
            'æøå, LATIN9 installation'        => ["Æble'GRP-ø", 'LATIN9'],
        ];
    }

    /** @return array<string, array{0:string}> the installation's charset ('' = the stack's own, UTF8) */
    public static function charsets(): array
    {
        return ['UTF-8 installation' => [''], 'LATIN9 installation' => ['LATIN9']];
    }

    /** The text of the page's onLoad alert, as the browser shows it. */
    private function alertMessage(string $html): string
    {
        $this->assertSame(1, preg_match('/onLoad="javascript:alert\(([^"]*)\)"/', $html, $m), 'the page alerts why');
        $message = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        $this->assertIsString($message, 'the alert gets one quoted string, which an apostrophe in its text does not end');
        return $message;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('alertCases')]
    public function test_the_alert_for_a_line_that_cannot_be_added_is_valid_javascript(string $varenr, string $encode): void
    {
        $item = $this->item($varenr);
        self::rows('UPDATE varer SET gruppe = 0 WHERE id = $1', [$item['id']]);
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page("id=$orderId", [], $encode)['html'], 'ordre');

        $form['vare0'] = $varenr;
        $form['dkan0'] = '1';
        $form['save'] = 'Gem';
        $html = $this->page("id=$orderId", $form, $encode)['html'];

        $this->assertSame([], self::lines($orderId), 'an item without an item group is not added');
        // opret_ordrelinje() puts its SQL-escaped copy of the number into this text, so an apostrophe shows twice
        // (includes/ordrefunc.php, unchanged by SST-1063); æøå must come through on either installation.
        $this->assertSame('Varenr ' . str_replace("'", "''", $varenr) . ' er ikke tilknyttet en varegruppe!', $this->alertMessage($html),
            'the alert shows the item number, æøå included');
    }

    /**
     * opret_ordrelinje() refuses a line on an order that is posted while Gem runs, with a UTF-8 text of its own
     * (includes/ordrefunc.php). On a LATIN9 installation that text must not be converted from ISO-8859-15 again.
     *
     * The page itself adds nothing to an order it reads as posted, so the test posts the order in the middle of the
     * request, as another user would: a trigger sets the order's status to 3 when Gem saves the Antal of the order's
     * existing line, which the page does before it adds the new line.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('charsets')]
    public function test_the_alert_for_an_order_posted_during_gem_keeps_its_danish_letters(string $encode): void
    {
        $existing = $this->item('SST1063PLAIN5');
        $new = $this->item('SST1063PLAIN6');
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page("id=$orderId", [], $encode)['html'], 'ordre');
        $form['vare0'] = $existing['varenr'];
        $form['dkan0'] = '1';
        $form['save'] = 'Gem';
        $form = PageForm::fields($this->page("id=$orderId", $form, $encode)['html'], 'ordre');
        $this->assertCount(1, self::lines($orderId), 'the order has its first line');
        $this->assertArrayHasKey('dkan1', $form, 'the line shows its Antal field');

        self::rows('CREATE FUNCTION sst1063_post_order() RETURNS trigger LANGUAGE plpgsql AS $f$
            BEGIN UPDATE ordrer SET status = 3 WHERE id = NEW.ordre_id; RETURN NEW; END $f$');
        self::rows('CREATE TRIGGER sst1063_post_order AFTER UPDATE OF antal ON ordrelinjer FOR EACH ROW
            WHEN (NEW.ordre_id = ' . $orderId . ') EXECUTE FUNCTION sst1063_post_order()');
        $form['dkan1'] = '2';
        $form['vare0'] = $new['varenr'];
        $form['dkan0'] = '1';
        $form['save'] = 'Gem';
        $html = $this->page("id=$orderId", $form, $encode)['html'];

        $this->assertSame([(string)$existing['id']], array_column(self::lines($orderId), 'vare_id'), 'no line is added to the posted order');
        $this->assertSame('Der kan ikke tilføjes linjer i en bogført ordre', $this->alertMessage($html));
    }
}
