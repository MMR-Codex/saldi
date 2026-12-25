<?php
// tests/characterization/includes/ordrefunc/LinjeopdatGroupStopWebserviceTest.test.php
//
// SST-1257: linjeopdat() (includes/ordrefunc.php), called by levering() for each delivered line, stops on two item group
// faults: the line's item group does not exist in the fiscal year («Varegruppe ikke opsat korrekt»), or it has no
// account for purchase or sale («Varegruppe .. mangler kontonummer»). It printed an alert and a redirect to ordre.php
// and went on, also when an API caller (webservice set: REST, SOAP, booking) delivered the order: the caller got a
// page in its answer, and without a sales account the line's update then failed in SQL. With webservice set
// linjeopdat() now returns the text when the line has no account to post on (no group or no sales account, and no
// account of its own on the line), as for the batch stops (SST-1248), and levering() returns it to the caller, which
// rolls back. A missing purchase account alone stays a warning, now without the alert in the caller's answer (bogfor()
// stops a stock item that needs it, SST-1008). From the order page (webservice empty) the alerts are as before.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1257 Created.
// 20261225 CL/MMR SST-1257 A missing item group with a line account answers OK without notices; the runner's stderr is read too (Codex round 1).

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class LinjeopdatGroupStopWebserviceTest extends CharacterizationTestCase
{
    /** @var list<int> grupper.id of the item groups a test made */
    private array $groups = [];

    protected function tearDown(): void
    {
        if ($this->groups) {
            self::rows('DELETE FROM grupper WHERE id = ANY($1::int[])', ['{' . implode(',', $this->groups) . '}']);
        }
        $this->groups = [];
    }

    /**
     * Each fault: its case, levering()'s answer to an API caller, and the alert the order page gets.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function stops(): array
    {
        return [
            'the item group does not exist' => [
                'missing',
                'Varegruppe ikke opsat korrekt, pos nr 2',
                "alert('Varegruppe ikke opsat korrekt, pos nr 2')",
            ],
            'the item group has no accounts' => [
                'accounts',
                'Varegruppe {g} mangler kontonummer for varekøb og/eller varesalg (Indstillinger -> Varegrp)',
                "alert('Varegruppe {g} mangler kontonummer for varek&oslash;b og/eller varesalg (Indstillinger -> Varegrp)')",
            ],
            'only the purchase account is missing: a warning' => [
                'purchase',
                'OK',
                "alert('Varegruppe {g} mangler kontonummer for varek&oslash;b og/eller varesalg (Indstillinger -> Varegrp)')",
            ],
            'no item group, but the line has an account of its own' => [
                'missinglineaccount',
                'OK',
                "alert('Varegruppe ikke opsat korrekt, pos nr 2')",
            ],
            'no accounts, but the line has an account of its own' => [
                'lineaccount',
                'OK',
                "alert('Varegruppe {g} mangler kontonummer for varek&oslash;b og/eller varesalg (Indstillinger -> Varegrp)')",
            ],
        ];
    }

    /** An API caller gets the stop as levering()'s answer, or OK for a warning; nothing is printed and no write fails. */
    #[DataProvider('stops')]
    public function testAWebserviceCallGetsTheStopBack(string $case, string $text, string $alert): void
    {
        [$orderId, $group, $items] = $this->orderFor($case);
        $before = $this->stock($items);

        $res = $this->deliver($orderId, 'webservice');

        self::assertSame(['returned' => str_replace('{g}', (string)$group, $text), 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        if ($text !== 'OK') {
            self::assertSame($before, $this->stock($items), 'stock moved');
        }
    }

    /** From the order page (webservice empty) the stop is the alert and the redirect it always was. */
    #[DataProvider('stops')]
    public function testTheOrderPageStillGetsTheAlert(string $case, string $text, string $alert): void
    {
        [$orderId, $group] = $this->orderFor($case);

        $res = $this->deliver($orderId, 'page');

        self::assertStringContainsString(str_replace('{g}', (string)$group, $alert), $res['printed']);
        self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0;URL=ordre.php?id=$orderId\">", $res['printed']);
    }

    /**
     * An order with a plain item on line 1 and the faulty item on line 2.
     *
     * @return array{0: int, 1: int, 2: list<int>} Order id, the faulty item's group number, the items whose stock is checked.
     */
    private function orderFor(string $case): array
    {
        $plain = self::$fx->item(['salgspris' => 100]);
        $item = self::$fx->item(['salgspris' => 100]);
        $group = 9600 + random_int(0, 99);
        $account = (string)self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar])['box4'];
        if ($case !== 'missing' && $case !== 'missinglineaccount') {
            // A copy of the fixture's item group (no stock, so no cost posting) without its accounts.
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)$group;
            $from['beskrivelse'] = 'Uden konti (test)';
            $from['box3'] = '';
            $from['box4'] = $case === 'purchase' ? $account : '';
            $from['box8'] = '';
            $from['box9'] = '';
            $cols = array_keys($from);
            $marks = implode(', ', array_map(fn (int $i): string => '$' . ($i + 1), array_keys($cols)));
            $this->groups[] = (int)self::one('INSERT INTO grupper (' . implode(', ', $cols) . ") VALUES ($marks) RETURNING id", array_values($from))['id'];
        }
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $plain, 'antal' => 1], ['item' => $item, 'antal' => 1]]);
        // The item and its line point at the group only now, so the fixture's order lines were made as for any item.
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [$group, $item['id']]);
        if ($case === 'lineaccount' || $case === 'missinglineaccount') {
            self::rows('UPDATE ordrelinjer SET bogf_konto = $1 WHERE ordre_id = $2 AND vare_id = $3', [(int)$account, $order['id'], $item['id']]);
        }
        return [$order['id'], $group, [$plain['id'], $item['id']]];
    }

    /**
     * @param list<int> $items
     * @return array<int, array{string, string}> Per item: varer.beholdning and the sum of lagerstatus.
     */
    private function stock(array $items): array
    {
        $out = [];
        foreach ($items as $id) {
            $out[$id] = [
                (string)self::one('SELECT beholdning FROM varer WHERE id = $1', [$id])['beholdning'],
                (string)self::one('SELECT COALESCE(sum(beholdning), 0) AS b FROM lagerstatus WHERE vare_id = $1', [$id])['b'],
            ];
        }
        return $out;
    }

    /** @return array{returned: ?string, printed: string, exited: bool, writeFailed: bool} */
    private function deliver(int $orderId, string $mode): array
    {
        // As the API callers do before levering(): every line is set to be delivered in full.
        self::rows('UPDATE ordrelinjer SET leveres = antal WHERE ordre_id = $1', [$orderId]);
        $res = self::runChild('run_levering_call.php', [$orderId, CharacterizationEnv::testDb(), $mode, 'quick', 'rollback']);
        $lines = array_values(array_filter(explode("\n", trim($res['stdout'])), 'strlen'));
        // linjeopdat()'s item group fields: an undefined one is a notice on stderr (or in the answer with display_errors).
        self::assertDoesNotMatchRegularExpression('/Undefined variable \$box\d/', $res['stdout'] . $res['stderr'], 'an item group field is read before it is set');
        return json_decode((string)end($lines), true);
    }
}
