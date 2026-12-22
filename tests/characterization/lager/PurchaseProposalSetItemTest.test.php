<?php
// tests/characterization/lager/PurchaseProposalSetItemTest.test.php
//
// SST-861: a set item (samlevare) bought ready-made from a supplier never reached the purchase
// proposal (Lager > Indkøb), and the item card gave a set item no way to get a supplier.
//
// The proposal's query read `AND v.samlevare != 'on'`, so every set item was left out, also one
// with a supplier line. The same test was false for an item whose samlevare field is NULL (one
// never saved on the item card), so such an item was left out as well. The item card drew the
// supplier lines and the Leverandøropslag button only when the item was not a set item, so the
// customer had to add the supplier line by SQL, and could not see or change it afterwards.
//
// Morten's decision 21/12: a set item with a supplier may be in the proposal and have supplier
// lines on the item card; other set items behave as today. A set item without a supplier is
// therefore still not in the proposal, and the card still shows it no supplier lines.
//
// The pages run in child processes (support/run_purchase_proposal_page.php and
// support/run_item_card_supplier_page.php) against a fresh test tenant with made-up data.
// Requires the local test database - skips cleanly otherwise.
//
// History:
// 20261221 CL/MMR SST-861 Created.
// 20261222 CL/SZ SST-861 Review of PR #1579: the supplier lines' texts are HTML-escaped on the card and come back unchanged on Gem.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class PurchaseProposalSetItemTest extends CharacterizationTestCase
{
    /** Prefix of every item number this test makes, so one search narrows the proposal to them. */
    private string $prefix = '';
    /** @var array{id:int, kontonr:string} */
    private array $supplier = ['id' => 0, 'kontonr' => ''];
    /** @var array<string, int> label => item id */
    private array $items = [];
    /** temp/<test db>, when this class made it */
    private static ?string $tempMade = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        // The proposal reads the packing quantity, which includes/opdat_4.0.php adds to installs; the
        // fresh test tenant is built from the schema files without it.
        self::rows('ALTER TABLE varer ADD COLUMN IF NOT EXISTS volume_lager float DEFAULT 1');
        // A save of the card writes temp/<db>/rest_api.log (sync_shop_price() on live), a folder the
        // login creates; these requests skip the login.
        $temp = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb();
        if (!is_dir($temp)) {
            mkdir($temp, 0770, true);
            self::$tempMade = $temp;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$tempMade !== null) {
            $dir = self::$tempMade;
            self::$tempMade = null;
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
                $file = $dir . '/' . $name;
                if (is_file($file) && !unlink($file)) {
                    throw new RuntimeException("could not remove $file");
                }
            }
            if (!rmdir($dir)) {
                throw new RuntimeException("could not remove $dir");
            }
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->prefix = 'sst861' . bin2hex(random_bytes(3));
        $this->supplier = self::$fx->creditor();
        $this->items = [];

        // A component for the set items, so they are set items with a parts list as on a real card.
        $part = self::$fx->item(['varenr' => $this->prefix . 'part', 'beholdning' => 0]);
        $this->items['part'] = $part['id'];

        // Each is stock-tracked, below its minimum (0 in stock, min 5, max 10) and so due for ordering.
        foreach (['setWithSupplier' => 'on', 'setWithoutSupplier' => 'on', 'plain' => '', 'neverSaved' => null] as $label => $samlevare) {
            $item = self::$fx->item([
                'varenr' => $this->prefix . $label,
                'beholdning' => 0,
                'min_lager' => 5,
                'max_lager' => 10,
            ]);
            $this->items[$label] = $item['id'];
            self::rows('UPDATE varer SET samlevare = $2 WHERE id = $1', [$item['id'], $samlevare]);
            if ($samlevare === 'on') {
                self::rows('INSERT INTO styklister (vare_id, indgaar_i, antal, posnr) VALUES ($1, $2, 2, 1)', [$part['id'], $item['id']]);
                self::rows("UPDATE varer SET delvare = 'on' WHERE id = $1", [$part['id']]);
            }
        }
        foreach (['setWithSupplier', 'plain', 'neverSaved'] as $label) {
            self::rows(
                "INSERT INTO vare_lev (lev_id, vare_id, posnr, lev_varenr, kostpris) VALUES ($1, $2, 1, $3, 40)",
                [$this->supplier['id'], $this->items[$label], 'L-' . $label]
            );
        }
    }

    protected function tearDown(): void
    {
        $ids = array_values($this->items);
        if ($ids !== []) {
            $list = implode(',', array_map('intval', $ids));
            self::rows("DELETE FROM vare_lev WHERE vare_id IN ($list)");
            self::rows("DELETE FROM styklister WHERE vare_id IN ($list) OR indgaar_i IN ($list)");
            self::rows("DELETE FROM lagerstatus WHERE vare_id IN ($list)");
            self::rows("DELETE FROM varer WHERE id IN ($list)");
        }
        if ($this->supplier['id']) {
            self::rows('DELETE FROM adresser WHERE id = $1', [$this->supplier['id']]);
        }
        self::rows("DELETE FROM datatables WHERE tabel_id = 'indkøb'");
    }

    /** The proposal, searched for this test's item numbers. */
    private function proposal(): string
    {
        $query = http_build_query(['search' => ['indkøb' => ['varenr' => $this->prefix]]]);
        return self::runChild('run_purchase_proposal_page.php', [CharacterizationEnv::sessionId(), $query])['stdout'];
    }

    /** Which of this test's items the proposal lists, by label. */
    private function listedLabels(string $html): array
    {
        $listed = [];
        foreach ($this->items as $label => $id) {
            // The proposal draws one quantity box per row, keyed by the item id.
            if (str_contains($html, "id='genb-$id'")) {
                $listed[] = $label;
            }
        }
        sort($listed);
        return $listed;
    }

    /** The item card of $label, optionally after a GET with $extra or a POST of $post. */
    private function card(string $label, array $extra = [], ?array $post = null): string
    {
        $args = [CharacterizationEnv::sessionId(), http_build_query(['id' => $this->items[$label]] + $extra)];
        if ($post !== null) {
            $args[] = http_build_query($post);
        }
        return self::runChild('run_item_card_supplier_page.php', $args)['stdout'];
    }

    /** @return list<array<string, mixed>> the item's supplier lines, by position */
    private function supplierLines(string $label): array
    {
        return self::rows('SELECT lev_id, posnr, lev_varenr, kostpris FROM vare_lev WHERE vare_id = $1 ORDER BY posnr, id', [$this->items[$label]]);
    }

    /** The reported bug: the set item with a supplier is in the proposal, the one without is not. */
    public function testASetItemWithASupplierIsInThePurchaseProposal(): void
    {
        $listed = $this->listedLabels($this->proposal());
        $this->assertContains('plain', $listed, 'the plain item with a supplier is listed, so the search reached the grid');
        $this->assertContains('setWithSupplier', $listed, 'a set item with a supplier is in the purchase proposal');
        $this->assertNotContains('setWithoutSupplier', $listed, 'a set item without a supplier stays out, as before');
        $this->assertNotContains('part', $listed, 'an item without a supplier stays out, as before');
    }

    /** The same test hid an item whose samlevare field is NULL: it is not a set item, so it is listed. */
    public function testAnItemWhoseSetFlagIsNullIsInThePurchaseProposal(): void
    {
        $this->assertContains('neverSaved', $this->listedLabels($this->proposal()));
    }

    /** The set item's row proposes the same quantity as for any item: up to max 10, from 0 in stock. */
    public function testTheSetItemRowProposesUpToMaximum(): void
    {
        $html = $this->proposal();
        $id = $this->items['setWithSupplier'];
        $this->assertMatchesRegularExpression("/id='genb-$id'[^>]*genbestil='10(\\.0+)?'/s", $html);
    }

    /** The item card of a set item shows its supplier line and the Leverandøropslag button. */
    public function testTheItemCardShowsTheSupplierLineOfASetItem(): void
    {
        $html = $this->card('setWithSupplier');
        $this->assertStringContainsString('Stykliste', $html, 'the card is drawn as a set item');
        $this->assertMatchesRegularExpression('/name=lev_varenr\[1\] value="L-setWithSupplier"/', $html, 'the supplier line is shown');
        $this->assertStringContainsString($this->supplier['kontonr'] . ':', $html, 'with the supplier account');
        $this->assertStringContainsString("name='supplierLookUp'", $html, 'the Leverandøropslag button is on the card');
    }

    /** Review of PR #1579: a quote or a tag in the supplier's item number or name is shown as text, and Gem keeps the value. */
    public function testTheSupplierLineTextsAreEscapedOnTheCard(): void
    {
        $itemNo = 'X"><script>alert(861)</script>';
        self::rows('UPDATE vare_lev SET lev_varenr = $2 WHERE vare_id = $1', [$this->items['setWithSupplier'], $itemNo]);
        self::rows('UPDATE adresser SET firmanavn = $2 WHERE id = $1', [$this->supplier['id'], 'A&B <i>Lev</i>']);

        $html = $this->card('setWithSupplier');
        $this->assertStringNotContainsString('<script>alert(861)', $html, 'the item number cannot leave the attribute');
        $this->assertStringContainsString('value="X&quot;&gt;&lt;script&gt;alert(861)&lt;/script&gt;"', $html);
        $this->assertStringContainsString(':A&amp;B &lt;i&gt;Lev&lt;/i&gt;', $html, 'the supplier name is text');

        $form = PageForm::fields($html, 'varekort');
        $this->assertSame($itemNo, $form['lev_varenr[1]'] ?? null, 'the form carries the item number as it is');
        $this->card('setWithSupplier', [], $form + ['saveItem' => 'Gem']);
        $this->assertSame($itemNo, $this->supplierLines('setWithSupplier')[0]['lev_varenr'], 'Gem keeps it');
    }

    /** A set item without a supplier shows no supplier lines, as before, but can be given a supplier. */
    public function testASetItemWithoutASupplierShowsNoSupplierLines(): void
    {
        $html = $this->card('setWithoutSupplier');
        $this->assertStringContainsString('Stykliste', $html, 'the card is drawn as a set item');
        $this->assertStringNotContainsString('name=lev_varenr[1]', $html);
        $this->assertStringContainsString("name='supplierLookUp'", $html, 'the Leverandøropslag button is on the card');
    }

    /** Leverandøropslag opens the supplier list, and picking a supplier there adds the line. */
    public function testASupplierCanBeAddedToASetItemOnTheCard(): void
    {
        $lookup = $this->card('setWithoutSupplier', [], PageForm::fields($this->card('setWithoutSupplier'), 'varekort') + ['supplierLookUp' => 'Leverandøropslag']);
        $this->assertStringContainsString('konto_id=' . $this->supplier['id'], $lookup, 'the lookup lists the supplier');

        $html = $this->card('setWithoutSupplier', ['konto_id' => $this->supplier['id'], 'vare_lev_id' => $this->supplier['id']]);
        $lines = $this->supplierLines('setWithoutSupplier');
        $this->assertCount(1, $lines, 'the picked supplier is added');
        $this->assertSame($this->supplier['id'], (int)$lines[0]['lev_id']);
        $this->assertStringContainsString('name=lev_varenr[1]', $html, 'and shown on the card');
    }

    /** Gem on a set item's card stores the supplier line's item number and price, and pos "-" removes it. */
    public function testSavingASetItemCardUpdatesAndRemovesItsSupplierLine(): void
    {
        $form = PageForm::fields($this->card('setWithSupplier'), 'varekort');
        $this->assertSame('L-setWithSupplier', $form['lev_varenr[1]'] ?? null, 'the form carries the supplier line');

        $form['lev_varenr[1]'] = 'NEW-861';
        $form['kostpris[1]'] = '55,50';
        $this->card('setWithSupplier', [], $form + ['saveItem' => 'Gem']);
        $lines = $this->supplierLines('setWithSupplier');
        $this->assertCount(1, $lines);
        $this->assertSame('NEW-861', $lines[0]['lev_varenr']);
        $this->assertEqualsWithDelta(55.5, (float)$lines[0]['kostpris'], 0.001);
        $this->assertSame('on', self::one('SELECT samlevare FROM varer WHERE id = $1', [$this->items['setWithSupplier']])['samlevare'], 'the item is still a set item');

        $form = PageForm::fields($this->card('setWithSupplier'), 'varekort');
        $form['lev_pos[1]'] = '-';
        $this->card('setWithSupplier', [], $form + ['saveItem' => 'Gem']);
        $this->assertSame([], $this->supplierLines('setWithSupplier'), 'pos - removes the supplier line');
    }
}
