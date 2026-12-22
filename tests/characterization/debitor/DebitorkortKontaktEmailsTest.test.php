<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';
require_once __DIR__ . '/../support/database/TestDatabase.php';

// 20261222 CL/MMR SST-1225 Customer card with only typed e-mail addresses.
//                 A card with an 'ordre' address and no main address showed the ordre address as the customer's «E-mail», copied it to adresser.email on Gem, and getKontaktEmail() used it for invoices and statements.
//                 Without a main address, adresser.email stays the stand-in, so customers whose real address was saved as a typed row keep it.
//                 The real debitorkortIncludes/kontaktEmails.php and includes/stdFunc/getKontaktEmail.php run in a child process (support/run_debitorkort_kontakt_emails.php) against an isolated schema.
//                 The page wiring is checked on its source.
final class DebitorkortKontaktEmailsTest extends TestCase
{
    private const RUNNER = __DIR__ . '/../support/run_debitorkort_kontakt_emails.php';
    private const PAGE = __DIR__ . '/../../../debitor/debitorkort.php';

    /** @var array<int, string> */
    private const EXPECTED = [
        "A card with only an ordre address shows an empty «E-mail» field",
        "The ordre address is listed under «Ekstra e-mails» with its own type",
        "Saving that card does not make the ordre address the customer's e-mail",
        "The ordre address is not used for invoices, statements or as the general e-mail",
        "The ordre address is still used for orders",
        "A main address added later becomes the «E-mail» field and the customer's e-mail, though its id is higher",
        "Invoices fall back to the main address, orders keep the ordre address",
        "The typed row is not the main slot; the page shows adresser.email there instead",
        "Invoices and reminders still get adresser.email when there is no main address",
        "A save with an empty «E-mail» field clears adresser.email, and the tilbud address is not used for invoices",
        "A row without a type is the main address",
        "The other rows follow in id order with their own types",
        "A card with a main address first works as before",
        "A customer without kontakt_emails rows still uses adresser.email",
        "A new card gets an empty main slot",
    ];

    /** @var array{exit:int, stdout:string, stderr:string}|null */
    private static ?array $run = null;

    /** @var string|null Why the database part is skipped, or null when it ran. */
    private static ?string $skipReason = null;

    /**
     * Runs the child runner once for the class, with the database connection passed through the environment.
     */
    public static function setUpBeforeClass(): void
    {
        self::$skipReason = CharacterizationEnv::unavailableReason();
        if (self::$skipReason !== null) {
            return;
        }
        $dsn = sprintf(
            "host='%s' dbname='%s' user='%s' password='%s' connect_timeout=3",
            addcslashes(CharacterizationEnv::pgHost(), "'\\"),
            addcslashes(TestDatabase::sqlFixture(static::class)->name(), "'\\"),
            addcslashes(CharacterizationEnv::pgUser(), "'\\"),
            addcslashes(CharacterizationEnv::pgPass(), "'\\")
        );
        // Through the environment, not argv, so the password is not visible in the process list.
        putenv('SALDI_KONTAKT_EMAILS_DSN=' . $dsn);
        try {
            self::$run = CharacterizationEnv::runChild(self::RUNNER);
        } finally {
            putenv('SALDI_KONTAKT_EMAILS_DSN');
        }
    }

    /**
     * The runner exits 0 and reports every expected check as passed, and no other check.
     */
    public function testEveryCheckPassed(): void
    {
        if (self::$skipReason !== null) {
            self::markTestSkipped(self::$skipReason);
        }
        $run = self::$run;
        self::assertNotNull($run);
        self::assertStringNotContainsString('FAIL:', $run['stdout'], $run['stdout'] . $run['stderr']);
        self::assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        foreach (self::EXPECTED as $label) {
            self::assertStringContainsString('PASS: ' . $label . "\n", $run['stdout'], "missing check: $label");
        }
        self::assertSame(count(self::EXPECTED), substr_count($run['stdout'], 'PASS: '), 'unexpected number of checks');
    }

    /**
     * The card loads its addresses and syncs adresser.email through the include, not by "first row of any type".
     * It needs no database, so it also runs in CI.
     */
    public function testTheCardUsesTheInclude(): void
    {
        $page = (string)file_get_contents(self::PAGE);
        self::assertStringContainsString("include_once(__DIR__ . '/debitorkortIncludes/kontaktEmails.php');", $page);
        self::assertStringContainsString('debitorkortLoadKontaktEmails((int)$id, (string)$charset)', $page);
        self::assertStringContainsString('debitorkortSyncMainEmail((int)$id);', $page);
        self::assertStringNotContainsString("SELECT email FROM kontakt_emails WHERE konto_id = '\$id' ORDER BY id LIMIT 1", $page);
        self::assertStringNotContainsString("SELECT * FROM kontakt_emails WHERE konto_id = '\$id' ORDER BY id", $page);
        self::assertStringContainsString('if (!$primary_email && isset($email)) $primary_email = $email;', $page, 'adresser.email is the stand-in for an empty main slot');
        self::assertStringContainsString('if ($mailfakt && ($primary_email || $kontakt_email_count > 1)) $mailfakt = "checked";', $page, '«brug mail» stays ticked on a card whose only addresses are typed rows');
        self::assertStringContainsString('$et_cur = strtolower($et_raw);', $page, 'extra e-mail types match case-insensitively');
        self::assertStringContainsString("\$et_label = (\$et_cur === '' || \$et_cur === 'hoved') ? 'Hoved' : htmlspecialchars(\$et_raw, ENT_QUOTES, \$charset);", $page, 'only a blank or hoved type is labelled Hoved');
    }
}
