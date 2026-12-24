<?php
// tests/characterization/debitor/MailKontoudtogEmailTest.test.php
//
// «Mail kontoudtog» (debitor/mail_kontoudtog.php, and kreditor/mail_kontoudtog.php for suppliers) looks up each
// account's statement address: the Kontoudtog row, else the main e-mail, else adresser.email. An address with a
// space had the space removed and was written back to adresser.email, whichever of the three it came from, and
// unescaped. A Kontoudtog address became the account's e-mail (SST-1225: a typed address never does), and an
// address with an apostrophe broke the update. Only adresser.email itself is cleaned now.
// All data is made up. Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261222 CL/SS SST-1225 Created (CodeRabbit).
// 20261223 CL/SS SST-1225 The e-mail field is escaped (CodeRabbit).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class MailKontoudtogEmailTest extends CharacterizationTestCase
{
    /** @var list<int> adresser.id of the accounts a test made */
    private array $accounts = [];

    protected function tearDown(): void
    {
        foreach ($this->accounts as $id) {
            self::rows('DELETE FROM kontakt_emails WHERE konto_id = $1', [$id]);
            self::rows('DELETE FROM adresser WHERE id = $1', [$id]);
        }
        $this->accounts = [];
    }

    /** @return array<string, array{0:string, 1:string}> page, art */
    public static function pages(): array
    {
        return ['customers' => ['debitor/mail_kontoudtog.php', 'D'], 'suppliers' => ['kreditor/mail_kontoudtog.php', 'K']];
    }

    /** @param list<array{0:string, 1:string}> $rows kontakt_emails [email, email_type] */
    private function account(string $art, string $email, array $rows = []): int
    {
        $id = ($art === 'K' ? self::$fx->creditor(['email' => $email]) : self::$fx->debtor(['email' => $email]))['id'];
        $this->accounts[] = $id;
        self::rows('UPDATE adresser SET email = $1 WHERE id = $2', [$email, $id]);
        foreach ($rows as [$address, $type]) {
            self::rows('INSERT INTO kontakt_emails (konto_id, email, email_type) VALUES ($1, $2, $3)', [$id, $address, $type]);
        }
        return $id;
    }

    /** The page as the account list opens it for one account. */
    private function open(string $page, int $id): array
    {
        $query = 'kontoliste=' . $id . '&kontoantal=1&dato_fra=01-01-' . date('Y') . '&dato_til=31-12-' . date('Y');
        $res = $this->runChildJson('run_debitor_order_page.php', [$query, CharacterizationEnv::sessionId(), '', $page]);
        $this->assertStringNotContainsString('Fatal error', $res['html']);
        return $res;
    }

    private static function adresserEmail(int $id): string
    {
        return (string)self::one('SELECT email FROM adresser WHERE id = $1', [$id])['email'];
    }

    #[DataProvider('pages')]
    public function test_a_statement_address_with_a_space_does_not_become_the_account_e_mail(string $page, string $art): void
    {
        $id = $this->account($art, '', [['konto udtog@kunde.test', 'kontoudtog']]);

        $this->open($page, $id);

        $this->assertSame('', self::adresserEmail($id), 'the Kontoudtog address is not written to adresser.email');
    }

    #[DataProvider('pages')]
    public function test_the_account_e_mail_with_a_space_is_still_cleaned(string $page, string $art): void
    {
        $id = $this->account($art, "o'brien @kunde.test");

        $this->open($page, $id);

        $this->assertSame("o'brien@kunde.test", self::adresserEmail($id), 'the space is removed, and the apostrophe no longer breaks the update');
    }

    #[DataProvider('pages')]
    public function test_the_e_mail_field_shows_the_account_e_mail_escaped(string $page, string $art): void
    {
        $id = $this->account($art, "x@kunde.test'><b>injected</b>");

        $html = $this->open($page, $id)['html'];

        $this->assertStringNotContainsString('<b>injected</b>', $html, 'the address is not markup on the page');
        $this->assertStringContainsString('x@kunde.test&#039;&gt;&lt;b&gt;injected&lt;/b&gt;', $html, 'the field shows the address as it is stored');
    }
}
