<?php
// 20261224 CL/MMR SST-1195 (live) A closed user (brugere.status false, 'f', 0 or '0') is not offered in the POS user-switch dialog.
//                 A switch to it is refused after its password, and the Ekspedient button (skift_bruger=2) does not switch to it.
//                 NULL, '', true and a ledger without the status column keep the user open.
//                 The real skift_bruger() runs in a child process (support/run_pos_closed_user_switch.php) with the database stood in for.
//                 It needs no database, so it also runs in CI.

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PosClosedUserSwitchTest extends TestCase
{
    /** The login's message (index/login.php) */
    private const CLOSED = 'Din bruger er lukket. Kontakt din administrator. / Your user is closed. Contact your administrator.';

    /**
     * Runs the runner for one case.
     *
     * @param array<string, mixed> $case
     * @return array{options: list<string>, alert: ?string, refresh: ?string, user: string, included: list<string>, writes: list<string>}
     */
    private static function runCase(array $case): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/support/run_pos_closed_user_switch.php', json_encode($case)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, "runner exit code $exit; output: $output $errors");
        $lines = array_values(array_filter(explode("\n", trim($output))));
        $result = $lines ? json_decode((string)end($lines), true) : null;
        self::assertIsArray($result, "runner output: $output $errors");
        self::assertSame('', $errors, 'PHP warnings: ' . $errors);
        return $result;
    }

    /**
     * Closed users are left out of the dialog, also the active user; users with status NULL, '' or true stay.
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
        self::assertSame(['kasse', 'anna', 'carl', 'emil'], self::runCase(['mode' => 'dialog', 'active' => 'kasse', 'users' => $users])['options']);
        // the active user closed while the till was open is not offered either
        self::assertSame(['anna', 'carl', 'emil', 'kasse'], self::runCase(['mode' => 'dialog', 'active' => 'bo', 'users' => $users])['options']);
        // a ledger without the status column: everybody as before
        $plain = [['name' => 'anna'], ['name' => 'bo'], ['name' => 'kasse']];
        self::assertSame(['kasse', 'anna', 'bo'], self::runCase(['mode' => 'dialog', 'active' => 'kasse', 'users' => $plain])['options']);
    }

    /**
     * A switch posted to a closed user is refused after the right password: nothing is written, the active user stays,
     * the login's message is shown and the dialog opens again. A wrong password still gives the wrong-password message.
     */
    public function testASwitchToAClosedUserIsRefusedAfterItsPassword(): void
    {
        foreach (['f', '0', false, 0] as $status) {
            $label = var_export($status, true);
            $result = self::runCase(['mode' => 'password', 'active' => 'kasse', 'name' => 'boss', 'targetStatus' => $status, 'passwordOk' => true]);
            self::assertSame('kasse', $result['user'], $label);
            self::assertSame([], $result['writes'], $label);
            self::assertSame([], $result['included'], $label);
            self::assertSame(self::CLOSED, json_decode((string)$result['alert']), $label);
            self::assertSame('pos_ordre.php?skift_bruger=1', $result['refresh'], $label);
        }
        $result = self::runCase(['mode' => 'password', 'active' => 'kasse', 'name' => 'boss', 'targetStatus' => 'f', 'passwordOk' => false]);
        self::assertSame('kasse', $result['user']);
        self::assertSame([], $result['writes']);
        self::assertSame("'tekst 1868'", $result['alert']);
    }

    /**
     * The Ekspedient button (skift_bruger=2, no password) does not switch to a closed user: nothing is written, the
     * active user stays, the login's message is shown and the till goes back to the order and menu.
     */
    public function testTheEkspedientButtonDoesNotSwitchToAClosedUser(): void
    {
        foreach (['f', '0', false, 0] as $status) {
            $label = var_export($status, true);
            $result = self::runCase(['mode' => 'ekspedient', 'active' => 'kasse', 'name' => 'boss', 'targetStatus' => $status]);
            self::assertSame('kasse', $result['user'], $label);
            self::assertSame([], $result['writes'], $label);
            self::assertSame(self::CLOSED, json_decode((string)$result['alert']), $label);
            self::assertSame('pos_ordre.php?id=12&menu_id=3', $result['refresh'], $label);
        }
    }

    /**
     * Open users (status true, 't', '1', NULL or '') and a ledger without the status column switch as before,
     * from the dialog and from the Ekspedient button.
     */
    public function testOpenUsersStillSwitch(): void
    {
        $cases = array_map(fn($s) => ['targetStatus' => $s], ['t', '1', true, 1, null, '']);
        $cases[] = [];
        foreach ($cases as $status) {
            $label = json_encode($status);
            $result = self::runCase(['mode' => 'password', 'active' => 'kasse', 'name' => 'boss', 'passwordOk' => true] + $status);
            self::assertSame('boss', $result['user'], $label);
            self::assertNull($result['alert'], $label);
            self::assertSame(['connect.php', 'online.php'], $result['included'], $label);
            self::assertCount(1, $result['writes'], $label);

            $result = self::runCase(['mode' => 'ekspedient', 'active' => 'kasse', 'name' => 'boss'] + $status);
            self::assertSame('boss', $result['user'], $label);
            self::assertNull($result['alert'], $label);
            self::assertCount(1, $result['writes'], $label);
            self::assertSame('pos_ordre.php?id=12&menu_id=3', $result['refresh'], $label);
        }
    }
}
