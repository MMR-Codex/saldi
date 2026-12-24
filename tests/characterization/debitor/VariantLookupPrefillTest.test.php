<?php
// tests/characterization/debitor/VariantLookupPrefillTest.test.php
//
// SST-1176: a variant picked in the item lookup on a sales order opens debitor/ordre.php with
// ?vare_id=<item>&vsc=<the variant's barcode>. The barcode is only in variant_varer, but ordreside()
// prefilled the new line by looking it up in varer: three PHP warnings and a line without description
// or price, and on an order with prices incl. VAT an item group query with kodenr='' (an SQL error,
// «Uforudset hændelse» and an error mail). The line is now prefilled from the picked item, the
// variant's text and its own price, as opret_ordrelinje() saves it on Gem.
// The same block read the VAT-free flag of an ordinary item from the unset $r2.
//
// Each case is driven as a user drives it, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1176 Created.
// 20261219 CL/MMR SST-1176 A variant text with a double quote is shown and saved in full (Codex r1).
// 20261224 CL/MMR SST-1176 Codex final re-test: two items with the same variant barcode save the picked one, and a gone variant drops the pick.
//                 The new line shows the timed offer or campaign price that Gem saves.
// 20261224 CL/MMR SST-1176 Codex r6: a 12-digit barcode beside its 0-padded twin on the same item saves the picked variant, in both insertion orders.
//                 A B2B customer's tier price comes before offers on the new line, as on Gem.
// 20261224 CL/MMR SST-1176 Codex r7: a B2B customer with tier price 0 and no offer gets the item's or variant's price on Gem, not 0; a typed 0 stays 0.
// 20261224 CL/MMR SST-1176 Codex r8: a cost under 1 kr. on a VAT-liable item with a price is kept on Gem, and opret_ordrelinje() raises no warning.
// 20261224 CL/MMR SST-1176 Review: two items with the same variant barcode, each with a note on the order line: the picked item gets its own note.
// 20261224 CL/MMR SST-1176 CodeRabbit: a typed 0 stays 0 for a B2B customer with a tier price on an order incl. VAT.
//                 Codex r12: a note without item number in a one-item catalog stays a text line with a typed 0 on an order incl. VAT.
//                 Codex r13: price text that is no number (100,00 kr., 1 000,00, 4o,00) still gets the tier price on an order incl. VAT, not a free line.
// 20261224 CL/MMR SST-1176 Review (CodeRabbit, Saul Zayn): 0(10 and 0,00( (a cost without its closing parenthesis) keep the tier price on an order incl. VAT; orders excl. VAT are covered as on the bases.
//                 Codex r15: other malformed costs (0(10)), 0((10), 0(10)5, 0(abc), 0()) keep it too, checked on the net and the gross price; 0(10) and 0(!) stay 0.
//                 Codex r16: a cost number with repeated separators (0(10,,50), 0(1,2,3), 0(10,5,0), 0(10..50)) keeps the tier price; 0(10,50) and 0(1.000,00) stay 0.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class VariantLookupPrefillTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** @var list<int> variant_typer.id of the variant types a test made */
    private array $variantTypes = [];
    /** @var array<int, string> item group kodenr => its box7 before a test made it VAT-free */
    private array $groupBox7 = [];
    /** @var array<string, string> DG kodenr => its box8 (B2B) before a test changed it */
    private array $debtorGroupBox8 = [];
    /** @var array<int, string> varer.id => varenr of the items a test hid from the one-item catalog check */
    private array $hiddenNumbers = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
    }

    protected function tearDown(): void
    {
        foreach ($this->hiddenNumbers as $itemId => $varenr) {
            self::rows('UPDATE varer SET varenr = $2 WHERE id = $1', [$itemId, $varenr]);
        }
        $this->hiddenNumbers = [];
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        if ($this->items) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM batch_salg WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM reservation WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM variant_varer WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varetilbud WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
        }
        if ($this->variantTypes) {
            self::rows('DELETE FROM variant_typer WHERE id = ANY($1::int[])', ['{' . implode(',', $this->variantTypes) . '}']);
        }
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        foreach ($this->groupBox7 as $kodenr => $box7) {
            self::rows("UPDATE grupper SET box7 = $1 WHERE art = 'VG' AND kodenr = $2 AND fiscal_year = $3", [$box7, (string)$kodenr, self::$fx->regnaar()]);
        }
        foreach ($this->debtorGroupBox8 as $kodenr => $box8) {
            self::rows("UPDATE grupper SET box8 = $1 WHERE art = 'DG' AND kodenr = $2 AND fiscal_year = $3", [$box8, (string)$kodenr, self::$fx->regnaar()]);
        }
        $this->debtorGroupBox8 = [];
        self::rows("DELETE FROM settings WHERE var_name = 'vatPrivateCustomers' AND var_grp = 'ordre'");
        $this->items = $this->debtors = $this->variantTypes = $this->groupBox7 = [];
    }

    /**
     * An item with one variant ($text) at its own price.
     *
     * @return array{id:int, varenr:string, gruppe:int, barcode:string, variant_id:int}
     */
    private function itemWithVariant(string $text = 'Rød', string $description = 'SST1176 bluse', float $itemPrice = 40.00, float $variantPrice = 80.00, ?string $barcode = null): array
    {
        $item = self::$fx->item(['beskrivelse' => $description, 'salgspris' => $itemPrice, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        $type = self::one("INSERT INTO variant_typer (variant_id, shop_id, beskrivelse) VALUES (0, 0, $1) RETURNING id", [$text]);
        $this->variantTypes[] = (int)$type['id'];
        $barcode ??= 'SST1176V' . $item['id'];
        $variant = self::one(
            'INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager, variant_salgspris, variant_kostpris) VALUES ($1, $2, 0, $3, 0, $4, 0) RETURNING id',
            [$item['id'], $type['id'], $barcode, $variantPrice]
        );
        return $item + ['barcode' => $barcode, 'variant_id' => (int)$variant['id']];
    }

    /** An active campaign price on the item (special_price) from two days ago to two days ahead, or one that ended two days ago. */
    private static function campaign(int $itemId, float $price, bool $active = true, string $type = ''): void
    {
        [$from, $to] = $active ? ['-2 days', '+2 days'] : ['-9 days', '-2 days'];
        self::rows(
            "UPDATE varer SET special_price = $2, specialtype = $3, special_from_date = $4, special_to_date = $5, special_from_time = '00:00:00', special_to_time = '23:59:59' WHERE id = $1",
            [$itemId, $price, $type, date('Y-m-d', strtotime($from)), date('Y-m-d', strtotime($to))]
        );
    }

    /** A timed offer (varetilbud) on the item that covers now: every weekday, all day, from two days ago to two days ahead. */
    private static function timedOffer(int $itemId, float $price): void
    {
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            self::rows(
                "INSERT INTO varetilbud (vare_id, startdag, slutdag, starttid, sluttid, ugedag, salgspris, kostpris) VALUES ($1, $2, $3, '00:00:00', '23:59:59', $4, $5, 0)",
                [$itemId, time() - 2 * 86400, time() + 2 * 86400, $weekday, $price]
            );
        }
    }

    /** Puts the test customers' debtor group (the first DG, as Fixtures::debtor() uses) in B2B (box8) or out of it. */
    private function b2b(bool $on): void
    {
        $group = self::one("SELECT kodenr, box8 FROM grupper WHERE art = 'DG' AND fiscal_year = $1 ORDER BY kodenr LIMIT 1", [self::$fx->regnaar()]);
        $this->assertNotNull($group, 'the tenant has a debtor group');
        $this->debtorGroupBox8[(string)$group['kodenr']] ??= (string)($group['box8'] ?? '');
        self::rows("UPDATE grupper SET box8 = $1 WHERE art = 'DG' AND kodenr = $2 AND fiscal_year = $3", [$on ? 'on' : '', (string)$group['kodenr'], self::$fx->regnaar()]);
    }

    /** Opens the order with the variant picked in the lookup, and saves the new line as shown (Gem). */
    private function pickAndSave(int $orderId, array $item): array
    {
        $picked = $this->page("id=$orderId&vare_id={$item['id']}&vsc=" . urlencode($item['barcode']));
        $this->assertSame([], self::pageProblems($picked));
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);
        return $picked;
    }

    /** Prices on the order page incl. VAT for private customers (the test's customers are private). */
    private static function pricesInclVat(): void
    {
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('vatPrivateCustomers', 'ordre', 'on')");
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
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function page(string $query, array $post = []): array
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => $res['warnings'] ?? []];
    }

    /** The request's warnings raised in debitor/ordre.php itself, and the SQL errors it ran into. */
    private static function pageProblems(array $page): array
    {
        $problems = array_values(array_filter($page['warnings'], static fn(string $w): bool =>
            str_starts_with($w, 'debitor/ordre.php:') || stripos($w, 'pg_query') !== false));
        if (stripos($page['html'], 'Uforudset') !== false) {
            $problems[] = 'the page shows «Uforudset hændelse»';
        }
        if (preg_match_all('/(invalid input syntax[^<"\n]*|syntax error[^<"\n]*)/i', $page['html'], $m)) {
            $problems = array_merge($problems, $m[1]);
        }
        return $problems;
    }

    /** @return array{beskrivelse:string, pris:string} the placeholders of the new line's Beskrivelse and Pris fields */
    private static function newLine(string $html): array
    {
        preg_match('/<textarea[^>]*name="beskrivelse0"[^>]*placeholder="([^"]*)"/', $html, $b);
        preg_match('/name="pris0" placeholder="([^"]*)"/', $html, $p);
        return ['beskrivelse' => html_entity_decode($b[1] ?? '', ENT_QUOTES, 'UTF-8'), 'pris' => $p[1] ?? ''];
    }

    /** @return list<array{vare_id:string, variant_id:string, pris:string, beskrivelse:string}> the order's item lines */
    private static function lines(int $orderId): array
    {
        return self::rows('SELECT vare_id, variant_id, pris::float8 AS pris, beskrivelse FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0 ORDER BY id', [$orderId]);
    }

    /** @return array<string, array{bool, string}> prices excl. or incl. VAT, and the variant's price as the new line shows it */
    public static function vatModes(): array
    {
        return [
            'prices excl. VAT' => [false, '80,00'],
            'prices incl. VAT' => [true, '100,00'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vatModes')]
    public function test_a_variant_picked_in_the_lookup_prefills_its_text_and_price(bool $inclVat, string $shownPrice): void
    {
        if ($inclVat) {
            self::pricesInclVat();
        }
        $item = $this->itemWithVariant();
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}&vsc=" . urlencode($item['barcode']));

        $this->assertSame([], self::pageProblems($picked), 'opening the order with the picked variant raises no warning or SQL error');
        $this->assertSame(['beskrivelse' => 'SST1176 bluse Rød', 'pris' => $shownPrice], self::newLine($picked['html']),
            'the new line shows the item\'s description with the variant\'s text, and the variant\'s own price');
        $form = PageForm::fields($picked['html'], 'ordre');
        $this->assertSame($item['barcode'], $form['vare0'] ?? '', 'the new line holds the variant\'s barcode');

        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);

        $this->assertSame([], array_filter(self::pageProblems($saved), static fn(string $p): bool => stripos($p, 'pg_query') !== false || stripos($p, 'syntax') !== false),
            'Gem runs no broken SQL');
        $lines = self::lines($orderId);
        $this->assertCount(1, $lines, 'Gem adds the variant as one line');
        $this->assertSame((string)$item['id'], $lines[0]['vare_id']);
        $this->assertGreaterThan(0, (int)$lines[0]['variant_id'], 'the line is the variant');
        $this->assertEqualsWithDelta(80.0, (float)$lines[0]['pris'], 0.001, 'the line keeps the variant\'s price, 80 excl. VAT');
    }

    /** An item with a quantity discount keeps the item's price, as opret_ordrelinje() saves it (SST-959). */
    public function test_a_variant_of_an_item_with_a_quantity_discount_shows_the_items_price(): void
    {
        $item = $this->itemWithVariant();
        self::rows("UPDATE varer SET m_antal = '2', m_rabat = '5', m_type = 'amount' WHERE id = $1", [$item['id']]);
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}&vsc=" . urlencode($item['barcode']));

        $this->assertSame([], self::pageProblems($picked));
        $this->assertSame(['beskrivelse' => 'SST1176 bluse Rød', 'pris' => '40,00'], self::newLine($picked['html']));
    }

    public function test_an_ordinary_item_picked_in_the_lookup_is_prefilled_as_before(): void
    {
        self::pricesInclVat();
        $item = self::$fx->item(['beskrivelse' => 'SST1176 almindelig', 'salgspris' => 40.00]);
        $this->items[] = (int)$item['id'];
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}");

        $this->assertSame([], self::pageProblems($picked));
        $this->assertSame(['beskrivelse' => 'SST1176 almindelig', 'pris' => '50,00'], self::newLine($picked['html']), 'the item\'s price incl. 25 % VAT');
    }

    public function test_a_vat_free_item_on_an_order_incl_vat_raises_no_warning(): void
    {
        self::pricesInclVat();
        $item = self::$fx->item(['beskrivelse' => 'SST1176 momsfri', 'salgspris' => 40.00]);
        $this->items[] = (int)$item['id'];
        $group = self::one("SELECT box7 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$fx->regnaar()]);
        $this->groupBox7[$item['gruppe']] = (string)($group['box7'] ?? '');
        self::rows("UPDATE grupper SET box7 = 'on' WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$fx->regnaar()]);
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}");

        $this->assertSame([], self::pageProblems($picked), 'no «Undefined variable $r2»');
        $this->assertSame(['beskrivelse' => 'SST1176 momsfri', 'pris' => '40,00'], self::newLine($picked['html']), 'no VAT on a VAT-free item');
    }

    /** The description is an attribute value: a double quote in the variant's text (an inch mark) does not end it. */
    public function test_a_variant_text_with_a_double_quote_is_shown_and_saved_in_full(): void
    {
        $item = $this->itemWithVariant('12" Rød');
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$item['id']}&vsc=" . urlencode($item['barcode']));

        $this->assertSame([], self::pageProblems($picked));
        $this->assertSame(['beskrivelse' => 'SST1176 bluse 12" Rød', 'pris' => '80,00'], self::newLine($picked['html']),
            'the placeholder holds the whole text');

        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);
        $lines = self::lines($orderId);
        $this->assertCount(1, $lines);
        $this->assertSame('SST1176 bluse 12" Rød', $lines[0]['beskrivelse'], 'Gem saves the whole text, raw');
    }

    /**
     * Two items have a variant with the same barcode. The lookup shows a link for each; the line shows the one picked,
     * and Gem saves that one (it saved the first item's variant whichever was picked).
     */
    public function test_two_items_with_the_same_variant_barcode_save_the_picked_one(): void
    {
        $barcode = 'SST1176DUP' . random_int(1000, 9999);
        $blouse = $this->itemWithVariant('Rød', 'SST1176 bluse', 40.00, 80.00, $barcode);
        $jacket = $this->itemWithVariant('Blå', 'SST1176 jakke', 60.00, 120.00, $barcode);

        foreach ([[$jacket, 'SST1176 jakke Blå', 120.0, '120,00'], [$blouse, 'SST1176 bluse Rød', 80.0, '80,00']] as [$item, $text, $price, $shown]) {
            $orderId = $this->emptyOrder();
            $picked = $this->pickAndSave($orderId, $item);
            $this->assertSame(['beskrivelse' => $text, 'pris' => $shown], self::newLine($picked['html']), 'the line shows the picked item\'s variant');

            $lines = self::lines($orderId);
            $this->assertCount(1, $lines);
            $this->assertSame((string)$item['id'], $lines[0]['vare_id'], "Gem saves the picked item ($text)");
            $this->assertSame((string)$item['variant_id'], (string)$lines[0]['variant_id'], 'and its variant');
            $this->assertSame($text, $lines[0]['beskrivelse']);
            $this->assertEqualsWithDelta($price, (float)$lines[0]['pris'], 0.001);
        }
    }

    /**
     * Two items have a variant with the same barcode, and each has its own note on the order line (varekort «note on
     * order line»). Gem saves the picked item with its variant's text, its price and its own note, whichever is picked
     * (the note came from the first item with the barcode).
     */
    public function test_two_items_with_the_same_variant_barcode_get_the_picked_items_note(): void
    {
        self::rows('ALTER TABLE varer ADD COLUMN IF NOT EXISTS note_on_orderline boolean DEFAULT false');
        $barcode = 'SST1176DUP' . random_int(1000, 9999);
        $blouse = $this->itemWithVariant('Rød', 'SST1176 bluse', 40.00, 80.00, $barcode);
        $jacket = $this->itemWithVariant('Blå', 'SST1176 jakke', 60.00, 120.00, $barcode);
        self::rows('UPDATE varer SET notes = $2, note_on_orderline = true WHERE id = $1', [$blouse['id'], 'NOTE-BLUSE']);
        self::rows('UPDATE varer SET notes = $2, note_on_orderline = true WHERE id = $1', [$jacket['id'], 'NOTE-JAKKE']);

        foreach ([[$jacket, "SST1176 jakke Blå\nNOTE-JAKKE", 120.0], [$blouse, "SST1176 bluse Rød\nNOTE-BLUSE", 80.0]] as [$item, $text, $price]) {
            $orderId = $this->emptyOrder();
            $this->pickAndSave($orderId, $item);

            $lines = self::lines($orderId);
            $this->assertCount(1, $lines);
            $this->assertSame((string)$item['id'], $lines[0]['vare_id'], 'Gem saves the picked item');
            $this->assertSame((string)$item['variant_id'], (string)$lines[0]['variant_id'], 'and its variant');
            $this->assertSame($text, $lines[0]['beskrivelse'], 'with its variant text and its own note');
            $this->assertEqualsWithDelta($price, (float)$lines[0]['pris'], 0.001);
        }
    }

    /** A pick whose variant is gone by Gem is dropped: the number is looked up as typed, as before. */
    public function test_a_pick_whose_variant_is_gone_is_dropped(): void
    {
        $barcode = 'SST1176DUP' . random_int(1000, 9999);
        $blouse = $this->itemWithVariant('Rød', 'SST1176 bluse', 40.00, 80.00, $barcode);
        $jacket = $this->itemWithVariant('Blå', 'SST1176 jakke', 60.00, 120.00, $barcode);
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$jacket['id']}&vsc=" . urlencode($barcode));
        $form = PageForm::fields($picked['html'], 'ordre');
        $this->assertSame((string)$jacket['id'], $form['pick_item0'] ?? '', 'the form carries the picked item');
        self::rows('DELETE FROM variant_varer WHERE id = $1', [$jacket['variant_id']]);
        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);

        $this->assertSame([], array_filter(self::pageProblems($saved), static fn(string $p): bool => stripos($p, 'pg_query') !== false));
        $lines = self::lines($orderId);
        $this->assertCount(1, $lines);
        $this->assertSame((string)$blouse['id'], $lines[0]['vare_id'], 'the only variant left with the barcode');
    }

    /** An edited number drops the pick: Gem adds what was typed. */
    public function test_an_edited_number_drops_the_pick(): void
    {
        $barcode = 'SST1176DUP' . random_int(1000, 9999);
        $this->itemWithVariant('Rød', 'SST1176 bluse', 40.00, 80.00, $barcode);
        $jacket = $this->itemWithVariant('Blå', 'SST1176 jakke', 60.00, 120.00, $barcode);
        $other = self::$fx->item(['beskrivelse' => 'SST1176 almindelig', 'salgspris' => 30.00]);
        $this->items[] = (int)$other['id'];
        $orderId = $this->emptyOrder();

        $picked = $this->page("id=$orderId&vare_id={$jacket['id']}&vsc=" . urlencode($barcode));
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['vare0'] = $other['varenr'];
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);

        $lines = self::lines($orderId);
        $this->assertCount(1, $lines);
        $this->assertSame((string)$other['id'], $lines[0]['vare_id']);
        $this->assertSame('0', (string)(int)$lines[0]['variant_id']);
    }

    /** @return array<string, array{string, float, string, string, float}> offer, the price shown excl. and incl. VAT, and the net price Gem saves */
    public static function offers(): array
    {
        return [
            'active campaign 60'               => ['campaign', 60.00, '60,00', '75,00', 60.0],
            'timed offer 48 over campaign 60'  => ['both', 48.00, '48,00', '60,00', 48.0],
            'campaign ended'                   => ['expired', 60.00, '80,00', '100,00', 80.0],
            'percent campaign keeps the price' => ['percent', 10.00, '80,00', '100,00', 80.0],
        ];
    }

    /**
     * The new line shows the price Gem saves when the field is left empty: a timed offer first, then an active campaign
     * price, then the variant's own price (opret_ordrelinje()).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('offers')]
    public function test_the_line_shows_the_offer_price_gem_saves(string $offer, float $price, string $shownExcl, string $shownIncl, float $saved): void
    {
        foreach ([false, true] as $inclVat) {
            if ($inclVat) {
                self::pricesInclVat();
            }
            $item = $this->itemWithVariant();
            match ($offer) {
                'campaign' => self::campaign($item['id'], $price),
                'both'     => [self::campaign($item['id'], 60.00), self::timedOffer($item['id'], $price)],
                'expired'  => self::campaign($item['id'], $price, false),
                'percent'  => self::campaign($item['id'], $price, true, 'percent'),
            };
            $orderId = $this->emptyOrder();

            $picked = $this->pickAndSave($orderId, $item);

            $this->assertSame(['beskrivelse' => 'SST1176 bluse Rød', 'pris' => $inclVat ? $shownIncl : $shownExcl], self::newLine($picked['html']),
                ($inclVat ? 'incl.' : 'excl.') . ' VAT: the line shows the price Gem saves');
            $lines = self::lines($orderId);
            $this->assertCount(1, $lines);
            $this->assertEqualsWithDelta($saved, (float)$lines[0]['pris'], 0.001, 'Gem saves this net price');
        }
    }

    /**
     * One item with a 13-digit variant barcode and a second variant with the same digits without the leading 0. Gem
     * takes a 12-digit number as either, so it saved whichever variant was inserted first. The picked one is saved now.
     */
    public function test_a_12_digit_barcode_beside_its_padded_twin_saves_the_picked_variant(): void
    {
        foreach (['13-digit variant first', '12-digit variant first'] as $order) {
            $digits = '9' . str_pad((string)random_int(0, 9999999999), 11, '0', STR_PAD_LEFT);
            $padded = '0' . $digits;
            [$firstCode, $secondCode] = $order === '13-digit variant first' ? [$padded, $digits] : [$digits, $padded];
            $item = $this->itemWithVariant('Rød', 'SST1176 bluse', 40.00, 80.00, $firstCode);
            $type = self::one("INSERT INTO variant_typer (variant_id, shop_id, beskrivelse) VALUES (0, 0, 'Blå') RETURNING id");
            $this->variantTypes[] = (int)$type['id'];
            $second = self::one(
                'INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager, variant_salgspris, variant_kostpris) VALUES ($1, $2, 0, $3, 0, 120, 0) RETURNING id',
                [$item['id'], $type['id'], $secondCode]
            );
            $variants = [
                ['barcode' => $firstCode, 'variant_id' => $item['variant_id'], 'text' => 'SST1176 bluse Rød', 'price' => 80.0, 'shown' => '80,00'],
                ['barcode' => $secondCode, 'variant_id' => (int)$second['id'], 'text' => 'SST1176 bluse Blå', 'price' => 120.0, 'shown' => '120,00'],
            ];
            foreach ($variants as $v) {
                $orderId = $this->emptyOrder();
                $picked = $this->pickAndSave($orderId, ['id' => $item['id'], 'barcode' => $v['barcode']]);
                $this->assertSame(['beskrivelse' => $v['text'], 'pris' => $v['shown']], self::newLine($picked['html']), "$order: the line shows the picked variant {$v['barcode']}");
                $lines = self::lines($orderId);
                $this->assertCount(1, $lines);
                $this->assertSame((string)$v['variant_id'], (string)$lines[0]['variant_id'], "$order: Gem saves the picked variant {$v['barcode']}");
                $this->assertSame($v['text'], $lines[0]['beskrivelse']);
                $this->assertEqualsWithDelta($v['price'], (float)$lines[0]['pris'], 0.001);
            }
        }
    }

    /**
     * @return array<string, array{bool, bool, float, string, bool, string, float}>
     *         variant?, B2B?, tier price, offer, prices incl. VAT?, the price shown, the net price Gem saves
     */
    public static function b2bCases(): array
    {
        return [
            'ordinary, B2B, tier 40 over campaign 30'         => [false, true, 40.0, 'campaign', false, '40,00', 40.0],
            'ordinary, not B2B, campaign 30'                  => [false, false, 40.0, 'campaign', false, '30,00', 30.0],
            'ordinary, B2B, tier 0: campaign 30'              => [false, true, 0.0, 'campaign', false, '30,00', 30.0],
            'ordinary, B2B, tier 40 over timed offer 30'      => [false, true, 40.0, 'timed', false, '40,00', 40.0],
            'variant, B2B, tier 40 over campaign 30'          => [true, true, 40.0, 'campaign', false, '40,00', 40.0],
            'variant, not B2B, campaign 30'                   => [true, false, 40.0, 'campaign', false, '30,00', 30.0],
            'ordinary, B2B, tier 40 incl. VAT, as entered'    => [false, true, 40.0, 'campaign', true, '40,00', 32.0],
            'ordinary, B2B, tier 0, no offer'                 => [false, true, 0.0, 'none', false, '40,00', 40.0],
            'ordinary, B2B, tier 0, no offer, incl. VAT'      => [false, true, 0.0, 'none', true, '50,00', 40.0],
            'ordinary, B2B, tier 0, campaign ended'           => [false, true, 0.0, 'expired', false, '40,00', 40.0],
            'ordinary, B2B, tier 0, percent campaign'         => [false, true, 0.0, 'percent', false, '40,00', 40.0],
            'variant, B2B, tier 0, no offer'                  => [true, true, 0.0, 'none', false, '80,00', 80.0],
            'variant, B2B, tier 0, no offer, incl. VAT'       => [true, true, 0.0, 'none', true, '100,00', 80.0],
            'variant, B2B, tier 0, campaign ended'            => [true, true, 0.0, 'expired', false, '80,00', 80.0],
            'variant, B2B, tier 0, percent campaign'          => [true, true, 0.0, 'percent', false, '80,00', 80.0],
        ];
    }

    /** A B2B customer's nonzero tier price comes before offers, on the new line as on Gem (opret_ordrelinje()). */
    #[\PHPUnit\Framework\Attributes\DataProvider('b2bCases')]
    public function test_a_b2b_tier_price_comes_before_offers(bool $variant, bool $b2b, float $tier, string $offer, bool $inclVat, string $shown, float $saved): void
    {
        $this->b2b($b2b);
        if ($inclVat) {
            self::pricesInclVat();
        }
        if ($variant) {
            $item = $this->itemWithVariant();
        } else {
            $item = self::$fx->item(['beskrivelse' => 'SST1176 almindelig', 'salgspris' => 40.00]);
            $this->items[] = (int)$item['id'];
        }
        self::rows('UPDATE varer SET tier_price = $2 WHERE id = $1', [$item['id'], $tier]);
        match ($offer) {
            'timed'    => self::timedOffer($item['id'], 30.00),
            'campaign' => self::campaign($item['id'], 30.00),
            'expired'  => self::campaign($item['id'], 30.00, false),
            'percent'  => self::campaign($item['id'], 10.00, true, 'percent'),
            'none'     => null,
        };
        $orderId = $this->emptyOrder();

        $query = "id=$orderId&vare_id={$item['id']}" . ($variant ? '&vsc=' . urlencode($item['barcode']) : '');
        $picked = $this->page($query);
        $this->assertSame([], self::pageProblems($picked));
        $this->assertSame($shown, self::newLine($picked['html'])['pris'], 'the line shows the price Gem saves');
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);

        $lines = self::lines($orderId);
        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta($saved, (float)$lines[0]['pris'], 0.001, 'Gem saves this net price');
        $this->assertSame((string)$item['id'], $lines[0]['vare_id']);
        if ($variant) {
            $this->assertSame((string)$item['variant_id'], (string)$lines[0]['variant_id'], 'the picked variant');
        }
        if ($offer === 'percent') {
            $rabat = self::one('SELECT rabat::float8 AS rabat FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
            $this->assertEqualsWithDelta(10.0, (float)$rabat['rabat'], 0.001, 'the percent campaign is the line\'s discount');
        }
    }

    /** A typed price wins for a B2B customer: a typed 0 stays 0 with tier price 0, and a typed 93 is kept over tier price 40. */
    public function test_a_typed_price_wins_for_a_b2b_customer(): void
    {
        $this->b2b(true);
        foreach ([[0.0, '0', 0.0], [40.0, '93', 93.0]] as [$tier, $typed, $saved]) {
            $item = $this->itemWithVariant();
            self::rows('UPDATE varer SET tier_price = $2 WHERE id = $1', [$item['id'], $tier]);
            $orderId = $this->emptyOrder();
            $picked = $this->page("id=$orderId&vare_id={$item['id']}&vsc=" . urlencode($item['barcode']));
            $form = PageForm::fields($picked['html'], 'ordre');
            $form['pris0'] = $typed;
            $form['save'] = 'Gem';
            $this->page("id=$orderId", $form);

            $lines = self::lines($orderId);
            $this->assertCount(1, $lines);
            $this->assertSame((string)$item['variant_id'], (string)$lines[0]['variant_id']);
            $this->assertEqualsWithDelta($saved, (float)$lines[0]['pris'], 0.001, "typed $typed with tier price $tier");
        }
    }

    /**
     * @return array<string, array{bool, bool, string, float}> variant, prices incl. VAT, the typed price, the net price Gem
     *     saves (tier price 40: incl. VAT 32 net; excl. VAT 40)
     */
    public static function typedPricesWithTierPrice(): array
    {
        $cases = [];
        foreach (['variant' => true, 'ordinary' => false] as $label => $variant) {
            // incl. VAT: only a valid zero is a typed 0; any other text that is no number falls back to the tier price
            $cases["incl. VAT, $label, 0"] = [$variant, true, '0', 0.0];
            $cases["incl. VAT, $label, 0,00"] = [$variant, true, '0,00', 0.0];
            $cases["incl. VAT, $label, 0,00 with a cost (10)"] = [$variant, true, '0,00(10)', 0.0];
            $cases["incl. VAT, $label, blank"] = [$variant, true, '', 32.0];
            $cases["incl. VAT, $label, 100,00"] = [$variant, true, '100,00', 80.0];
            $cases["incl. VAT, $label, 100,00 kr."] = [$variant, true, '100,00 kr.', 32.0];
            $cases["incl. VAT, $label, 1 000,00"] = [$variant, true, '1 000,00', 32.0];
            $cases["incl. VAT, $label, 4o,00"] = [$variant, true, '4o,00', 32.0];
            // a zero with one complete cost at the end (a number or !) is a valid zero
            $cases["incl. VAT, $label, 0(10)"] = [$variant, true, '0(10)', 0.0];
            $cases["incl. VAT, $label, 0(!)"] = [$variant, true, '0(!)', 0.0];
            $cases["incl. VAT, $label, 0(10,50)"] = [$variant, true, '0(10,50)', 0.0];
            $cases["incl. VAT, $label, 0(1.000,00)"] = [$variant, true, '0(1.000,00)', 0.0];
            // a malformed cost is no valid zero: the whole entry must be valid, so these keep the tier price as on the bases
            foreach (['0(10', '0,00(', '0(10))', '0((10)', '0(10)5', '0(abc)', '0()', '0(10,,50)', '0(1,2,3)', '0(10,5,0)', '0(10..50)'] as $typed) {
                $cases["incl. VAT, $label, malformed $typed"] = [$variant, true, $typed, 32.0];
            }
            // excl. VAT: as on the bases, the price the parser gives is kept (text that is no number gives 0)
            $cases["excl. VAT, $label, 0"] = [$variant, false, '0', 0.0];
            $cases["excl. VAT, $label, 0,00(10)"] = [$variant, false, '0,00(10)', 0.0];
            $cases["excl. VAT, $label, blank"] = [$variant, false, '', 40.0];
            $cases["excl. VAT, $label, 100,00"] = [$variant, false, '100,00', 100.0];
            foreach (['0(10', '0,00(', '0(10))', '0(10)5', '0(abc)', '0(10,,50)'] as $typed) {
                $cases["excl. VAT, $label, malformed $typed"] = [$variant, false, $typed, 0.0];
            }
        }
        return $cases;
    }

    /**
     * A typed 0 stays 0 for a B2B customer with a nonzero tier price on an order incl. VAT too (CodeRabbit on #1526).
     * The VAT was taken out of the typed 0 with afrund(), which gave a float 0 that opret_ordrelinje() read as no price,
     * so the line got the tier price; on an order excl. VAT the typed 0 was kept. Price text that is no number still
     * falls back to the tier price as before, not to a free line (Codex r13), and so does a malformed cost such as
     * «0(10» (CodeRabbit and Saul Zayn on #1526), «0(10))» (Codex r15) or a cost like «0(10,,50)» (Codex r16).
     * Orders excl. VAT behave as on the bases.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedPricesWithTierPrice')]
    public function test_a_typed_price_with_a_tier_price(bool $variant, bool $inclVat, string $typed, float $saved): void
    {
        $this->b2b(true);
        if ($inclVat) {
            self::pricesInclVat();
        }
        if ($variant) {
            $item = $this->itemWithVariant();
        } else {
            $item = self::$fx->item(['beskrivelse' => 'SST1176 almindelig', 'salgspris' => 40.00]);
            $this->items[] = (int)$item['id'];
        }
        self::rows('UPDATE varer SET tier_price = 40 WHERE id = $1', [$item['id']]);
        $orderId = $this->emptyOrder();
        $picked = $this->page("id=$orderId&vare_id={$item['id']}" . ($variant ? '&vsc=' . urlencode($item['barcode']) : ''));
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['pris0'] = $typed;
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);

        $lines = self::lines($orderId);
        $this->assertCount(1, $lines, 'Gem adds the line');
        $this->assertSame((string)$item['id'], $lines[0]['vare_id']);
        $vat = $inclVat ? 'incl.' : 'excl.';
        $this->assertEqualsWithDelta($saved, (float)$lines[0]['pris'], 0.001, "typed '$typed' with tier price 40 on an order $vat VAT");
        if ($inclVat) {
            $gross = self::one('SELECT vat_price::float8 AS vat_price FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
            $this->assertEqualsWithDelta($saved * 1.25, (float)$gross['vat_price'], 0.001, "typed '$typed': the gross price incl. 25% VAT");
        }
    }

    /** @return array<string, array{bool, bool, string, bool}> variant item, prices incl. VAT, the typed price, whether Gem uses the one item */
    public static function oneItemNotes(): array
    {
        return [
            'incl. VAT, blank'             => [false, true, '', false],
            'incl. VAT, 0'                 => [false, true, '0', false],
            'incl. VAT, 0,00'              => [false, true, '0,00', false],
            'incl. VAT, 100'               => [false, true, '100', true],
            'excl. VAT, blank'             => [false, false, '', false],
            'excl. VAT, 100'               => [false, false, '100', true],
            'variant item, incl. VAT, 0'   => [true, true, '0', false],
            'variant item, incl. VAT, 0,00' => [true, true, '0,00', false],
        ];
    }

    /**
     * With one numbered item in the catalog, a note without item number is saved as a text line unless a nonzero price
     * is typed (then the one item is used, as before). A typed 0 on an order incl. VAT stays a text line (Codex r12):
     * the typed-0 fix for the tier price must not make the 0 count as a price here.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('oneItemNotes')]
    public function test_a_note_in_a_one_item_catalog(bool $variant, bool $inclVat, string $typed, bool $usesItem): void
    {
        if ($inclVat) {
            self::pricesInclVat();
        }
        if ($variant) {
            $item = $this->itemWithVariant();
        } else {
            $item = self::$fx->item(['beskrivelse' => 'SST1176 eneste', 'salgspris' => 40.00]);
            $this->items[] = (int)$item['id'];
        }
        foreach (self::rows("SELECT id, varenr FROM varer WHERE id <> $1 AND COALESCE(varenr, '') <> ''", [$item['id']]) as $other) {
            $this->hiddenNumbers[(int)$other['id']] = (string)$other['varenr'];
        }
        self::rows("UPDATE varer SET varenr = '' WHERE id <> $1 AND COALESCE(varenr, '') <> ''", [$item['id']]);
        $orderId = $this->emptyOrder();

        $form = PageForm::fields($this->page("id=$orderId")['html'], 'ordre');
        $form['beskrivelse0'] = 'SST1176 pakkenote';
        $form['pris0'] = $typed;
        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);

        $this->assertStringNotContainsString('Brug stregkode', $saved['html'], 'no variant barcode alert');
        $lines = self::rows('SELECT vare_id, antal::float8 AS antal, pris::float8 AS pris, beskrivelse FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
        $this->assertCount(1, $lines, 'Gem saves one line');
        $this->assertSame('SST1176 pakkenote', $lines[0]['beskrivelse']);
        if ($usesItem) {
            $this->assertSame((string)$item['id'], (string)$lines[0]['vare_id'], 'a nonzero price uses the one item');
        } else {
            $this->assertNull($lines[0]['vare_id'], 'a text line without item');
            $this->assertNull($lines[0]['antal'], 'a text line without quantity');
            $this->assertNull($lines[0]['pris'], 'a text line without price');
        }
    }

    /**
     * A VAT-liable item with a price and a cost under 1 kr. (0.50) keeps that cost on Gem. opret_ordrelinje() read the
     * sales price from the VAT lookup's row, so the cost was taken as a margin fraction (40 * 0.50 = 20) with a warning.
     * An item with sales price 0 still takes such a cost as a margin fraction (fast_db).
     */
    public function test_a_cost_under_1_kr_is_kept_on_an_item_with_a_price(): void
    {
        foreach ([true, false] as $b2b) {
            $this->b2b($b2b);
            foreach ([false, true] as $variant) {
                if ($variant) {
                    $item = $this->itemWithVariant();
                } else {
                    $item = self::$fx->item(['beskrivelse' => 'SST1176 almindelig', 'salgspris' => 40.00]);
                    $this->items[] = (int)$item['id'];
                }
                self::rows('UPDATE varer SET kostpris = 0.5, tier_price = 0 WHERE id = $1', [$item['id']]);
                $orderId = $this->emptyOrder();
                $picked = $this->page("id=$orderId&vare_id={$item['id']}" . ($variant ? '&vsc=' . urlencode($item['barcode']) : ''));
                $form = PageForm::fields($picked['html'], 'ordre');
                $form['save'] = 'Gem';
                $saved = $this->page("id=$orderId", $form);

                $label = ($b2b ? 'B2B ' : '') . ($variant ? 'variant' : 'ordinary item');
                // (includes/ordrefunc.php also warns on a tenant with a form language but no VSPR group, before and after SST-1176)
                $this->assertSame([], array_values(array_filter($saved['warnings'], static fn(string $w): bool => str_contains($w, 'ordrefunc.php') && str_contains($w, 'salgspris'))), "$label: no warning about salgspris in opret_ordrelinje()");
                $line = self::one('SELECT variant_id, pris::float8 AS pris, kostpris::float8 AS kostpris, fast_db::float8 AS fast_db FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
                $this->assertNotNull($line, "$label: Gem adds the line");
                $this->assertEqualsWithDelta($variant ? 80.0 : 40.0, (float)$line['pris'], 0.001, "$label: price");
                $this->assertEqualsWithDelta(0.5, (float)$line['kostpris'], 0.001, "$label: the cost is kept");
                $this->assertEqualsWithDelta(0.0, (float)$line['fast_db'], 0.001, "$label: no margin fraction");
                if ($variant) {
                    $this->assertSame((string)$item['variant_id'], (string)$line['variant_id']);
                }
            }
        }

        // Control: sales price 0 and cost 0.50 is a margin fraction of the typed price, as before.
        $this->b2b(false);
        $item = self::$fx->item(['beskrivelse' => 'SST1176 nulpris', 'salgspris' => 0.00]);
        $this->items[] = (int)$item['id'];
        self::rows('UPDATE varer SET kostpris = 0.5 WHERE id = $1', [$item['id']]);
        $orderId = $this->emptyOrder();
        $picked = $this->page("id=$orderId&vare_id={$item['id']}");
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['pris0'] = '100';
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);
        $line = self::one('SELECT pris::float8 AS pris, kostpris::float8 AS kostpris, fast_db::float8 AS fast_db FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
        $this->assertNotNull($line);
        $this->assertEqualsWithDelta(100.0, (float)$line['pris'], 0.001);
        $this->assertEqualsWithDelta(0.5, (float)$line['fast_db'], 0.001, 'a zero-priced item takes the cost as a margin fraction');
        $this->assertEqualsWithDelta(50.0, (float)$line['kostpris'], 0.001);
    }
}
