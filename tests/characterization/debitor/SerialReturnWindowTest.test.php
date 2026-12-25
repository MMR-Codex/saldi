<?php
// tests/characterization/debitor/SerialReturnWindowTest.test.php
//
// SST-1258: the Serienumre window (debitor/serienummer.php) of a return line lists the serial numbers of the invoice line
// it credits, checked when marked for return (serienr.salgslinje_id = minus the credited line). The mark stays when
// the credit note puts the serial number back in stock (SST-1247 leaves it and no longer takes it back twice). So on a
// second credit note of the same line the window showed the serial number already back as chosen, and saving the
// window with it unchecked set its mark back to sold, while its copy stayed in stock. Such a serial number is now
// shown as returned, without a checkbox, and saving the window leaves its mark alone.
//
// Driven as a user drives it, through support/run_serienummer_page.php (GET to open the window, POST to save it), on
// sales, credit notes and deliveries made as SerialReturnRestoreTest makes them. Made-up data only.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1258 Created.
// 20261225 CL/MMR SST-1258 A window with nothing left to return saves nothing and raises no notice; a purchase return (KO) is saved as before (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class SerialReturnWindowTest extends CharacterizationTestCase
{
    private static string $tempDir = '';
    private static bool $madeTempDir = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // levering() logs its writes to ../temp/<tenant db>/; the test makes that folder if it is missing, and removes it again.
        self::$tempDir = dirname(__DIR__, 3) . '/temp/' . CharacterizationEnv::testDb();
        self::$madeTempDir = !is_dir(self::$tempDir) && mkdir(self::$tempDir, 0700, true);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$madeTempDir) {
            foreach (array_diff(scandir(self::$tempDir) ?: [], ['.', '..']) as $name) {
                if (is_file(self::$tempDir . '/' . $name)) {
                    unlink(self::$tempDir . '/' . $name);
                }
            }
            rmdir(self::$tempDir);
        }
        parent::tearDownAfterClass();
    }

    /** @return array<string, array{string}> A credit note, or a return line on an ordinary order. */
    public static function returnKinds(): array
    {
        return ['credit note (DK)' => ['DK'], 'order return line (DO)' => ['DO']];
    }

    /**
     * Two serial numbers sold on one invoice line; the first credit note of one unit took SN-A back. The return line of
     * a second credit note of the same line: its window, and the ids of SN-A and SN-B.
     *
     * @return array{item: array, saleLine: int, returnLine: int, order: int, a: int, b: int}
     */
    private function secondReturn(string $art): array
    {
        $debtor = self::$fx->debtor();
        $item = self::$fx->item(['salgspris' => 100, 'kostpris' => 50]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        $sale = self::$fx->order($debtor, [['item' => $item, 'antal' => 2]], ['status' => 3]);
        $saleLine = self::lineIds($sale['id'])[0];
        self::rows("UPDATE ordrelinjer SET serienr = 'on', leveret = antal WHERE id = $1", [$saleLine]);
        foreach (['SN-A', 'SN-B'] as $sn) {
            self::rows('INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 1, $3)', [$item['id'], $saleLine, $sn]);
        }
        $first = $this->returnOrder($debtor, $item, $saleLine, 'DK');
        self::rows('UPDATE serienr SET salgslinje_id = $1 WHERE vare_id = $2 AND serienr = $3', [-$saleLine, $item['id'], 'SN-A']);
        self::assertSame('OK', $this->runChildJson('run_levering_call.php', [$first, CharacterizationEnv::testDb(), 'page', 'quick', 'commit'])['returned']);
        self::assertSame(['SN-A'], $this->inStock($item), 'the first credit note put SN-A back');

        $second = $this->returnOrder($debtor, $item, $saleLine, $art);
        $ids = [];
        foreach (self::rows('SELECT id, serienr FROM serienr WHERE vare_id = $1 AND abs(salgslinje_id) = $2', [$item['id'], $saleLine]) as $r) {
            $ids[$r['serienr']] = (int)$r['id'];
        }
        return ['item' => $item, 'saleLine' => $saleLine, 'returnLine' => self::lineIds($second)[0], 'order' => $second, 'a' => $ids['SN-A'], 'b' => $ids['SN-B']];
    }

    /** The window of a second return of the line shows SN-A as returned, not as chosen, and offers SN-B. */
    #[DataProvider('returnKinds')]
    public function testASerialNumberAlreadyBackIsShownAsReturned(string $art): void
    {
        $made = $this->secondReturn($art);

        $html = $this->window($made['returnLine']);

        self::assertMatchesRegularExpression('#<tr><td>SN-A</td><td>Returneret</td></tr>#', $html, 'SN-A is shown as returned');
        self::assertDoesNotMatchRegularExpression('#name="sn_id\[\d+\]" value="' . $made['a'] . '"#', $html, 'SN-A has no field in the form');
        self::assertDoesNotMatchRegularExpression('#<input type="checkbox" name="valg\[\d+\]" checked>#', $html, 'nothing is chosen for the new credit note');
        self::assertMatchesRegularExpression('#<tr><td>SN-B</td><td><input type="checkbox" name="valg\[1\]" ></td></tr>#', $html, 'SN-B can be chosen');
        self::assertStringContainsString("name=\"sn_antal\" value='1'", $html);
    }

    /**
     * The window as it was before (SN-A posted as a row, unchecked; SN-B checked) is saved: SN-A keeps its mark and stays
     * returned, SN-B is marked; delivering the second return then puts SN-B back, and each serial number is in stock once.
     */
    #[DataProvider('returnKinds')]
    public function testSavingTheWindowKeepsTheMarkOfASerialNumberAlreadyBack(string $art): void
    {
        $made = $this->secondReturn($art);
        $post = [
            'sn_antal' => '2', 'sn_id' => ['1' => (string)$made['a'], '2' => (string)$made['b']],
            'serienr' => ['1' => 'SN-A', '2' => 'SN-B'], 'valg' => ['2' => 'on'],
            'retur_linje_id' => ['1' => (string)-$made['saleLine'], '2' => (string)$made['saleLine']],
            'antal' => '-1', 'kred_linje_id' => (string)$made['saleLine'], 'vare_id' => (string)$made['item']['id'],
            'ordre_id' => (string)$made['order'], 'leveres' => '-1', 'status' => '0', 'art' => $art, 'submit' => 'Gem',
        ];

        $this->window($made['returnLine'], http_build_query($post));

        self::assertSame(
            ['SN-A' => -$made['saleLine'], 'SN-B' => -$made['saleLine']],
            [
                'SN-A' => (int)self::one('SELECT salgslinje_id FROM serienr WHERE id = $1', [$made['a']])['salgslinje_id'],
                'SN-B' => (int)self::one('SELECT salgslinje_id FROM serienr WHERE id = $1', [$made['b']])['salgslinje_id'],
            ],
            'SN-A keeps its return mark, SN-B is marked for return'
        );
        $res = $this->runChildJson('run_levering_call.php', [$made['order'], CharacterizationEnv::testDb(), 'page', 'quick', 'commit']);
        self::assertSame('OK', $res['returned'], json_encode($res));
        self::assertSame(['SN-A', 'SN-B'], $this->inStock($made['item']), 'each serial number is in stock once');
    }

    /**
     * Only one serial number was sold, and it is back: the second return's window has nothing to choose, and saving it as
     * the browser posts it (no rows) changes nothing and raises no notice on the page.
     */
    #[DataProvider('returnKinds')]
    public function testAWindowWithNothingLeftToReturnSavesNothing(string $art): void
    {
        $debtor = self::$fx->debtor();
        $item = self::$fx->item(['salgspris' => 100, 'kostpris' => 50]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        $sale = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $saleLine = self::lineIds($sale['id'])[0];
        self::rows("UPDATE ordrelinjer SET serienr = 'on', leveret = antal WHERE id = $1", [$saleLine]);
        self::rows('INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 1, $3)', [$item['id'], $saleLine, 'SN-A']);
        $first = $this->returnOrder($debtor, $item, $saleLine, 'DK');
        self::rows('UPDATE serienr SET salgslinje_id = $1 WHERE vare_id = $2', [-$saleLine, $item['id']]);
        self::assertSame('OK', $this->runChildJson('run_levering_call.php', [$first, CharacterizationEnv::testDb(), 'page', 'quick', 'commit'])['returned']);
        $second = $this->returnOrder($debtor, $item, $saleLine, $art);
        $line = self::lineIds($second)[0];
        $rows = self::rows('SELECT id, kobslinje_id, salgslinje_id, serienr FROM serienr WHERE vare_id = $1 ORDER BY id', [$item['id']]);

        self::assertStringContainsString("name=\"sn_antal\" value='0'", $this->window($line), 'nothing to choose');
        $post = [
            'antal' => '-1', 'kred_linje_id' => (string)$saleLine, 'vare_id' => (string)$item['id'], 'ordre_id' => (string)$second,
            'sn_antal' => '0', 'leveres' => '-1', 'status' => '0', 'art' => $art, 'submit' => 'Gem',
        ];
        $res = self::runChild('run_serienummer_page.php', [CharacterizationEnv::sessionId(), 'linje_id=' . $line, http_build_query($post)]);

        self::assertSame($rows, self::rows('SELECT id, kobslinje_id, salgslinje_id, serienr FROM serienr WHERE vare_id = $1 ORDER BY id', [$item['id']]), 'serial numbers changed');
        self::assertSame([], self::saveNotices($res['stderr']), 'the save raised notices');
    }

    /** A purchase return (KO) is outside this fix: its window is saved as before, so an unchecked row goes to salgslinje_id 0. */
    public function testAPurchaseReturnIsSavedAsBefore(): void
    {
        $made = $this->secondReturn('DO');
        $ko = self::$fx->order(self::$fx->debtor(), [['item' => $made['item'], 'antal' => -1]], ['art' => 'KO']);
        $koLine = self::lineIds($ko['id'])[0];
        self::rows('UPDATE ordrelinjer SET kred_linje_id = $1 WHERE id = $2', [$made['saleLine'], $koLine]);
        $post = [
            'sn_antal' => '1', 'sn_id' => ['1' => (string)$made['a']], 'serienr' => ['1' => 'SN-A'],
            'antal' => '-1', 'kred_linje_id' => (string)$made['saleLine'], 'vare_id' => (string)$made['item']['id'],
            'ordre_id' => (string)$ko['id'], 'leveres' => '-1', 'status' => '0', 'art' => 'KO', 'submit' => 'Gem',
        ];

        $this->window($koLine, http_build_query($post));

        self::assertSame(0, (int)self::one('SELECT salgslinje_id FROM serienr WHERE id = $1', [$made['a']])['salgslinje_id'], 'as before the fix');
    }

    /** @return list<string> The notices debitor/serienummer.php raised on the posted rows, from the runner's diagnostics line. */
    private static function saveNotices(string $stderr): array
    {
        if (!preg_match('/CHARTEST_DIAGNOSTICS (\[.*\])\s*$/', $stderr, $m)) {
            return ['no diagnostics line'];
        }
        // The page's older notices (an absent batch_kob_id in the query string) are not this test's business.
        $own = '/"(serienr|sn_id|sn_tjek|valg|retur_linje_id)"|in_array|saveSerialReturnMarks/';
        return array_values(array_filter((array)json_decode($m[1], true), static fn (string $d): bool => str_contains($d, 'serienummer.php') && preg_match($own, $d) === 1));
    }

    /** The window's HTML: a GET, or a POST of $post. */
    private function window(int $lineId, ?string $post = null): string
    {
        $args = [CharacterizationEnv::sessionId(), 'linje_id=' . $lineId];
        if ($post !== null) {
            $args[] = $post;
        }
        $res = self::runChild('run_serienummer_page.php', $args);
        self::assertStringNotContainsString('Fatal error', $res['stdout'] . $res['stderr']);
        return (string)$res['stdout'];
    }

    /** A credit note (DK) or an order (DO) with one return line of one unit, crediting $saleLine. */
    private function returnOrder(array $debtor, array $item, int $saleLine, string $art): int
    {
        $order = self::$fx->order($debtor, [['item' => $item, 'antal' => -1]], ['art' => $art]);
        self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = $1 WHERE ordre_id = $2", [$saleLine, $order['id']]);
        return $order['id'];
    }

    /** @return list<int> */
    private static function lineIds(int $orderId): array
    {
        return array_map(static fn (array $r): int => (int)$r['id'], self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1 ORDER BY posnr, id', [$orderId]));
    }

    /** @return list<string> The item's serial numbers in stock (salgslinje_id 0), one entry per row. */
    private function inStock(array $item): array
    {
        return array_map(static fn (array $r): string => $r['serienr'], self::rows('SELECT serienr FROM serienr WHERE vare_id = $1 AND salgslinje_id = 0 ORDER BY serienr, id', [$item['id']]));
    }
}
