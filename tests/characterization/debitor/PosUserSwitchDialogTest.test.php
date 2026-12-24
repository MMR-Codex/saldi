<?php
// 20261130 CL/MMR MB-162 The POS user-switch dialog preselects exactly the user the Ekspedient button asked for.
//                 The real skift_bruger() runs in a child process (support/run_pos_user_switch_dialog.php) with the database stood in for.
//                 It needs no database, so it also runs in CI.
// 20261203 CL/MMR MB-162 The Ekspedient URL skift_bruger=2 runs the page's real GET block and writes nothing (no update of online).
//                 It only opens the dialog with that user preselected; skift_bruger=1 and a malformed brugernavn behave the same.
// 20261203 CL/MMR MB-162 runCase() fails the test when the runner exits with a nonzero code, also when it printed valid JSON.
// 20261217 CL/MMR SST-1128 The dialog keeps the order, table and menu it was opened from, and the posted switch (the page's real POST block) goes back to them after a right and after a wrong password.
//                 The timeout switch (id=0) keeps the usual choice of order.
// 20261220 CL/MMR SST-1128 Review (Saul 19/12): the switch links carry the side and bottom menu; an order moved to another table while the dialog was open comes back on its new table; a finished sale is not reopened after the right password.
// 20261224 CL/MMR SST-1195 A closed user (brugere.status false, 'f', 0 or '0') is not offered in the dialog, and a posted switch to it is refused after the right password; the active user stays.
//                 NULL, '', true and a ledger without the status column keep the user open.
//                 Codex r1: the PHPDoc covers status rows and the optional html; a raw case must report its html.

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PosUserSwitchDialogTest extends TestCase
{
    /**
     * Shows the dialog for one case.
     *
     * @param list<string|array{name: string, status: mixed}> $users User names, or rows with brugere.status (SST-1195)
     * @return list<array{name: string, selected: bool}>
     */
    private static function dialog(array $users, string $active, string $preselect): array
    {
        return self::runCase(['users' => $users, 'active' => $active, 'preselect' => $preselect])['options'];
    }

    /**
     * Runs the runner for one case.
     *
     * @param array<string, mixed> $case
     * @return array{options: list<array{name: string, selected: bool}>, hidden: array<string, string>, refresh: ?string,
     *     alert: bool, user: string, included: list<string>, writes: list<string>, html?: string}
     *     html only for a case with "raw" (SST-1195)
     */
    private static function runCase(array $case): array
    {
        $case = json_encode($case);
        $process = proc_open([PHP_BINARY, __DIR__ . '/support/run_pos_user_switch_dialog.php', $case],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        // the runner prints its JSON from a shutdown callback, so a failing child can still print valid output
        self::assertSame(0, $exit, "runner exit code $exit; output: $output $errors");
        $lines = array_values(array_filter(explode("\n", trim($output))));
        $result = $lines ? json_decode((string)end($lines), true) : null;
        self::assertIsArray($result, "runner output: $output $errors");
        self::assertSame('', $errors, 'PHP warnings: ' . $errors);
        return $result;
    }

    /**
     * @param list<array{name: string, selected: bool}> $options
     * @return list<string>
     */
    private static function selected(array $options): array
    {
        return array_values(array_map(fn($o) => $o['name'], array_filter($options, fn($o) => $o['selected'])));
    }

    /**
     * The user names 01 and 1 are different users: asking for one preselects only that one.
     */
    public function testNumericLookingUserNamesAreNotConfused(): void
    {
        $users = ['01', '1', 'anna'];
        self::assertSame(['01'], self::selected(self::dialog($users, 'anna', '01')));
        self::assertSame(['1'], self::selected(self::dialog($users, 'anna', '1')));
    }

    /**
     * The active user is listed first and once; with 01 active, the user 1 is still offered, and the other way round.
     */
    public function testTheActiveUserIsListedOnceAndTheOtherNumericUserStaysInTheList(): void
    {
        $users = ['01', '1', 'anna'];
        $options = self::dialog($users, '01', '1');
        self::assertSame(['01', '1', 'anna'], array_map(fn($o) => $o['name'], $options));
        self::assertSame(['1'], self::selected($options));

        $options = self::dialog($users, '1', '01');
        self::assertSame(['1', '01', 'anna'], array_map(fn($o) => $o['name'], $options));
        self::assertSame(['01'], self::selected($options));
    }

    /**
     * The match ignores case, an unknown name preselects nothing, and no name keeps the active user first and unselected.
     */
    public function testCaseUnknownAndEmptyPreselection(): void
    {
        $users = ['Anna', 'bo'];
        self::assertSame(['Anna'], self::selected(self::dialog($users, 'bo', 'ANNA')));
        self::assertSame([], self::selected(self::dialog($users, 'bo', 'nosuch')));
        $options = self::dialog($users, 'bo', '');
        self::assertSame([], self::selected($options));
        self::assertSame('bo', $options[0]['name']);
    }

    /**
     * The Ekspedient URL used to switch the session's user without a password. Now it writes nothing and only opens
     * the dialog with that user preselected; the user changes only after the password is posted.
     */
    public function testTheEkspedientUrlWritesNothingAndOnlyOpensTheDialog(): void
    {
        $users = ['boss', 'kasse'];
        foreach (['2', '1'] as $mode) {
            $result = self::runCase(['users' => $users, 'active' => 'kasse', 'get' => ['skift_bruger' => $mode, 'brugernavn' => 'boss']]);
            self::assertSame([], $result['writes'], "skift_bruger=$mode");
            self::assertSame(['kasse', 'boss'], array_map(fn($o) => $o['name'], $result['options']), "skift_bruger=$mode");
            self::assertSame(['boss'], self::selected($result['options']), "skift_bruger=$mode");
        }

        $result = self::runCase(['users' => $users, 'active' => 'kasse', 'get' => ['skift_bruger' => '2', 'brugernavn' => ['boss']]]);
        self::assertSame([], $result['writes']);
        self::assertSame([], self::selected($result['options']));
    }

    /**
     * The dialog opened from an order keeps its order, table and menu as hidden fields, whole numbers only.
     * The timeout switch sends id=0, so it keeps nothing and the till chooses the order as before.
     */
    public function testTheDialogKeepsTheOrderTableAndMenu(): void
    {
        $users = ['boss', 'kasse'];
        $get = ['skift_bruger' => '1', 'brugernavn' => 'boss', 'id' => '12', 'bordnr' => '0', 'bundmenu' => '5'];
        $result = self::runCase(['users' => $users, 'active' => 'kasse', 'get' => $get]);
        self::assertSame(['retur_id' => '12', 'retur_bordnr' => '0', 'retur_bundmenu' => '5'], $result['hidden']);
        self::assertSame(['boss'], self::selected($result['options']));
        self::assertSame([], $result['writes']);

        $result = self::runCase(['users' => $users, 'active' => 'kasse', 'get' => ['skift_bruger' => '1', 'id' => '0', 'menuvalg' => '7']]);
        self::assertSame([], $result['hidden']);

        $get = ['skift_bruger' => '1', 'id' => '12 or 1=1', 'bordnr' => '', 'sidemenu' => ['3'], 'menu_id' => '-1'];
        $result = self::runCase(['users' => $users, 'active' => 'kasse', 'get' => $get]);
        self::assertSame([], $result['hidden']);
    }

    /**
     * The right password switches the user before the order is chosen, and the till goes back to the same order, table and menu.
     */
    public function testTheRightPasswordSwitchesAndGoesBackToTheOrder(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'skift_password' => 'OK', 'retur_id' => '12', 'retur_bordnr' => '3', 'retur_bundmenu' => '5'];
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true]);
        self::assertSame('boss', $result['user']);
        self::assertFalse($result['alert']);
        self::assertSame('pos_ordre.php?id=12&bordnr=3&bundmenu=5', $result['refresh']);
        self::assertCount(1, $result['writes']);
        self::assertStringContainsString("set brugernavn='boss'", $result['writes'][0]);
        self::assertSame(['connect.php', 'online.php'], $result['included']);
    }

    /**
     * A wrong password leaves the user and writes nothing; the alert comes before the till, which goes back to the same order.
     */
    public function testAWrongPasswordKeepsTheUserAndGoesBackToTheOrder(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'skift_password' => 'OK', 'retur_id' => '12', 'retur_sidemenu' => '4'];
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => false]);
        self::assertSame('kasse', $result['user']);
        self::assertTrue($result['alert']);
        self::assertSame('pos_ordre.php?id=12&sidemenu=4', $result['refresh']);
        self::assertSame([], $result['writes']);
        self::assertSame([], $result['included']);
    }

    /**
     * The timeout switch has no order to go back to: the right password leads to the usual choice of order,
     * a wrong one opens the dialog again.
     */
    public function testTheTimeoutSwitchKeepsTheUsualChoiceOfOrder(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'skift_password' => 'OK'];
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true]);
        self::assertSame('boss', $result['user']);
        self::assertSame('pos_ordre.php?', $result['refresh']);

        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => false]);
        self::assertSame('kasse', $result['user']);
        self::assertTrue($result['alert']);
        self::assertSame('pos_ordre.php?skift_bruger=1', $result['refresh']);
    }

    /**
     * The user names 1 and 01 are different users: switching between them works both ways.
     */
    public function testSwitchingBetweenTheUsers1And01(): void
    {
        foreach ([['1', '01'], ['01', '1']] as [$from, $to]) {
            $post = ['ny_bruger' => $to, 'kode' => 'x', 'retur_id' => '12'];
            $result = self::runCase(['active' => $from, 'post' => $post, 'passwordOk' => true]);
            self::assertSame($to, $result['user'], "$from -> $to");
            self::assertCount(1, $result['writes'], "$from -> $to");
            self::assertStringContainsString("set brugernavn='$to'", $result['writes'][0]);
            self::assertSame('pos_ordre.php?id=12', $result['refresh']);
        }
    }

    /**
     * A post without a user name (or with a malformed one) switches nothing and goes back to the order.
     */
    public function testAPostWithoutAUserNameSwitchesNothing(): void
    {
        foreach (['', ['boss']] as $name) {
            $result = self::runCase(['active' => 'kasse', 'post' => ['ny_bruger' => $name, 'kode' => 'x', 'retur_id' => '12'], 'passwordOk' => true]);
            self::assertSame('kasse', $result['user']);
            self::assertSame([], $result['writes']);
            self::assertSame('pos_ordre.php?id=12', $result['refresh']);
        }
    }

    /**
     * Saul 19/12: the links that open the dialog sent only id and bordnr, so the till came back on the first menu.
     * They now carry the side and bottom menu shown; the menu the link is drawn in takes its own slot.
     */
    public function testTheSwitchLinksCarryTheSideAndBottomMenu(): void
    {
        $query = fn(array $m) => self::runCase(['active' => 'kasse', 'menuQuery' => $m])['query'];
        self::assertSame('&sidemenu=4&bundmenu=9', $query(['sidemenu' => '4', 'bundmenu' => '9']));
        self::assertSame('&sidemenu=4&bundmenu=9', $query(['sidemenu' => '4', 'bundmenu' => '', 'menu' => 'bundmenu', 'menuId' => '9']), 'the Bruger button in the second bottom menu');
        self::assertSame('&sidemenu=6&bundmenu=9', $query(['sidemenu' => '4', 'bundmenu' => '9', 'menu' => 'sidemenu', 'menuId' => '6']));
        self::assertSame('', $query([]), 'no menu chosen: the till chooses as before');
        self::assertSame('&bundmenu=9', $query(['sidemenu' => '4 or 1=1', 'bundmenu' => '9']), 'only whole numbers');
        // Codex r3: no menu in the address (the till chose the default): the menu the link is drawn in is still passed on
        self::assertSame('&sidemenu=4&bundmenu=9', $query(['sidemenu' => '4', 'menu' => 'bundmenu', 'menuId' => '9']), 'bottom menu chosen by the till');
        self::assertSame('&sidemenu=6', $query(['menu' => 'sidemenu', 'menuId' => '6']), 'side menu chosen by the till, no bottom menu');
        self::assertSame('&bundmenu=2', $query(['menu' => 'bundmenu', 'menuId' => 2]), 'a number from the database');
        self::assertSame('', $query(['menu' => 'other', 'menuId' => '9']), 'only the two menu slots');

        // every link that opens the dialog from a button carries both menus; the timeout links (id=0) stay as they were
        $source = (string)file_get_contents(__DIR__ . '/../../../includes/posmenufunc.php');
        preg_match_all('/^.*skift_bruger=[12].*$/m', $source, $lines);
        $links = array_values(array_filter($lines[0], fn($l) => strpos($l, 'id=$id&skift_bruger=') !== false));
        self::assertCount(4, $links);
        foreach ($links as $line) {
            self::assertStringContainsString('posUserSwitchMenuQuery(', $line);
        }
    }

    /**
     * CodeRabbit 17/12 / Saul 19/12: a sale moved from table 1 to 3 while the dialog was open comes back on table 3,
     * after the right and after the wrong password.
     */
    public function testAnOrderMovedToAnotherTableComesBackOnItsNewTable(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'retur_id' => '12', 'retur_bordnr' => '1', 'retur_bundmenu' => '5'];
        foreach ([true, false] as $ok) {
            $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => $ok, 'order' => ['nr' => '3', 'status' => '1']]);
            self::assertSame('pos_ordre.php?id=12&bordnr=3&bundmenu=5', $result['refresh'], $ok ? 'right password' : 'wrong password');
        }
        // on the same table, without a table, or gone: as the dialog had it
        foreach ([['nr' => '1', 'status' => '1'], ['nr' => null, 'status' => '1'], null] as $order) {
            $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true, 'order' => $order]);
            self::assertSame('pos_ordre.php?id=12&bordnr=1&bundmenu=5', $result['refresh']);
        }
    }

    /**
     * momocoder14 18/12: a switch while a finished sale (a receipt) is on screen opened that receipt again. After the
     * right password the till starts the next sale (on the same table); after a wrong one it goes back to the receipt.
     */
    public function testAFinishedSaleIsNotReopenedAfterTheRightPassword(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'retur_id' => '12', 'retur_bordnr' => '2'];
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true, 'order' => ['nr' => '2', 'status' => '3']]);
        self::assertSame('boss', $result['user']);
        self::assertSame('pos_ordre.php?bordnr=2', $result['refresh']);

        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => false, 'order' => ['nr' => '2', 'status' => '3']]);
        self::assertSame('pos_ordre.php?id=12&bordnr=2', $result['refresh']);
    }

    /**
     * SST-1195: closed users are left out of the dialog, also the active user; users with status NULL, '' or true stay.
     */
    public function testClosedUsersAreNotOffered(): void
    {
        $users = [
            ['name' => 'anna', 'status' => 't'],
            ['name' => 'bo', 'status' => 'f'],
            ['name' => 'carl', 'status' => null],
            ['name' => 'dora', 'status' => '0'],
            ['name' => 'emil', 'status' => ''],
            ['name' => 'finn', 'status' => false],
            ['name' => 'gry', 'status' => 0],
            ['name' => 'kasse', 'status' => true],
        ];
        $names = fn(array $options) => array_map(fn($o) => $o['name'], $options);
        self::assertSame(['kasse', 'anna', 'carl', 'emil'], $names(self::dialog($users, 'kasse', '')));
        // the Ekspedient button asking for a closed user preselects nothing
        self::assertSame([], self::selected(self::dialog($users, 'kasse', 'bo')));
        // the active user closed while the till was open is not offered either
        self::assertSame(['anna', 'carl', 'emil', 'kasse'], $names(self::dialog($users, 'bo', '')));
        // a ledger without the status column: everybody as before
        self::assertSame(['kasse', 'anna', 'bo'], $names(self::dialog(['anna', 'bo', 'kasse'], 'kasse', '')));
    }

    /**
     * SST-1195: a switch posted to a closed user (also with its user name sent directly) is refused after the right
     * password: nothing is written, the active user stays, an alert is shown and the till goes back to the order.
     * A wrong password still gives the wrong-password message.
     */
    public function testASwitchToAClosedUserIsRefused(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'retur_id' => '12', 'retur_bordnr' => '3'];
        foreach (['f', '0', false, 0] as $status) {
            $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true, 'targetStatus' => $status]);
            $label = var_export($status, true);
            self::assertSame('kasse', $result['user'], $label);
            self::assertSame([], $result['writes'], $label);
            self::assertSame([], $result['included'], $label);
            self::assertTrue($result['alert'], $label);
            self::assertSame('pos_ordre.php?id=12&bordnr=3', $result['refresh'], $label);
        }

        // the timeout switch (no order): the dialog opens again
        $result = self::runCase(['active' => 'kasse', 'post' => ['ny_bruger' => 'boss', 'kode' => 'x'], 'passwordOk' => true, 'targetStatus' => 'f']);
        self::assertSame('kasse', $result['user']);
        self::assertSame('pos_ordre.php?skift_bruger=1', $result['refresh']);

        // wrong password to a closed user: refused as before
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => false, 'targetStatus' => 'f']);
        self::assertSame('kasse', $result['user']);
        self::assertSame([], $result['writes']);
    }

    /**
     * SST-1195: the message for a closed user is the login's, and it is quoted for the onLoad attribute.
     */
    public function testTheClosedMessageIsTheLoginsAndSafelyQuoted(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'retur_id' => '12'];
        $source = (string)file_get_contents(__DIR__ . '/../../../debitor/pos_ordre.php');
        $login = (string)file_get_contents(__DIR__ . '/../../../index/login.php');
        self::assertStringContainsString('Din bruger er lukket. Kontakt din administrator. / Your user is closed. Contact your administrator.', $login);
        self::assertStringContainsString('Din bruger er lukket. Kontakt din administrator. / Your user is closed. Contact your administrator.', $source);
        $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true, 'targetStatus' => 'f', 'raw' => true]);
        self::assertArrayHasKey('html', $result, 'a "raw" case reports the page output');
        $html = (string)$result['html'];
        self::assertStringContainsString('onLoad="javascript:alert(&quot;Din bruger er lukket.', $html);
    }

    /**
     * SST-1195: open users (status true, 't', '1', NULL or '') and a ledger without the status column switch as before.
     */
    public function testOpenUsersStillSwitch(): void
    {
        $post = ['ny_bruger' => 'boss', 'kode' => 'x', 'retur_id' => '12'];
        foreach (['t', '1', true, 1, null, ''] as $status) {
            $result = self::runCase(['active' => 'kasse', 'post' => $post, 'passwordOk' => true, 'targetStatus' => $status]);
            $label = var_export($status, true);
            self::assertSame('boss', $result['user'], $label);
            self::assertFalse($result['alert'], $label);
            self::assertCount(1, $result['writes'], $label);
            self::assertSame('pos_ordre.php?id=12', $result['refresh'], $label);
        }
    }
}
