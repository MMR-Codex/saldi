<?php
// tests/characterization/includes/OpenpostSplitPaymentTest.test.php
//
// Udlign (includes/udlign_openpost.php) can split a payment: the user lowers
// the amount of the post being settled, and the rest is written as a new open
// post with the same text, voucher and dates. The new post's text, voucher and
// project were put into the SQL unescaped, so a payment whose text holds an
// apostrophe ("Indbetaling O'Brien") stopped with a database error and could
// not be split.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// The copied text is escaped as it comes from the database, without a second
// conversion: on a LATIN9 installation, text whose bytes also read as UTF-8
// ("PÃ©", "10×²") must reach the rest unchanged.
//
// History:
// 20261225 CL/MMR SST-1276 Created.
// 20261225 CL/MMR SST-1276 The rest keeps text and project byte for byte on a LATIN9 installation (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OpenpostSplitPaymentTest extends CharacterizationTestCase
{
    /**
     * Open Udlign for one post, lower the amount in its form and press Opdater, as the browser does.
     * $charset runs the page as on an installation of that charset ('' = the stack's own).
     *
     * @param array<string,mixed> $post the anchor post row
     * @return array{exit:int, stdout:string, stderr:string}
     */
    private static function splitTo(array $post, string $belob, string $charset = ''): array
    {
        $page = self::runChild('run_udlign_openpost_page.php', [
            CharacterizationEnv::sessionId(),
            json_encode(['get' => ['post_id' => (string)$post['id']]]),
            $charset,
        ]);
        $fields = PageForm::fields($page['stdout'], 'alignOpenpost');
        self::assertArrayHasKey('belob', $fields, 'the form offers the amount to split');
        $fields['belob'] = $belob;
        $fields['submit'] = 'Opdater';
        parse_str(http_build_query($fields), $form);
        return self::runChild('run_udlign_openpost_page.php', [CharacterizationEnv::sessionId(), json_encode(['post' => $form]), $charset]);
    }

    /** A payment of 1000,00 on a debtor, with the given text and project. */
    private static function payment(string $text, string $project = ''): array
    {
        $debtor = self::$fx->debtor();
        $id = self::$fx->openPost($debtor, -1000.00, 3, '7001');
        self::rows("UPDATE openpost SET beskrivelse = $1, refnr = 12, kladde_id = 0, projekt = $2 WHERE id = $3", [$text, $project, $id]);
        return self::one('SELECT id, konto_id, faktnr, amount FROM openpost WHERE id = $1', [$id]);
    }

    /** @return list<array<string,string>> the debtor's open posts, the anchor first */
    private static function postsOf(array $post): array
    {
        return self::rows(
            'SELECT id, amount, beskrivelse, refnr, projekt, faktnr, udlignet FROM openpost WHERE konto_id = $1 ORDER BY id',
            [$post['konto_id']]
        );
    }

    public function test_a_payment_whose_text_has_an_apostrophe_can_be_split(): void
    {
        $post = self::payment("Indbetaling O'Brien", "P'1");

        $res = self::splitTo($post, '-600,00');

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page stopped:\n" . substr($res['stdout'], 0, 2000));
        $this->assertStringNotContainsString('splitPayment.php', $res['stderr'], 'the split raises no PHP warning');
        $posts = self::postsOf($post);
        $this->assertCount(2, $posts, 'the rest is written as a new open post');
        $this->assertEqualsWithDelta(-600.00, (float)$posts[0]['amount'], 0.001, 'the settled post keeps the new amount');
        $this->assertEqualsWithDelta(-400.00, (float)$posts[1]['amount'], 0.001, 'the new post carries the rest');
        $this->assertSame("Indbetaling O'Brien", $posts[1]['beskrivelse'], 'the text is copied as it is');
        $this->assertSame("P'1", $posts[1]['projekt'], 'the project is copied as it is');
        $this->assertSame('', (string)$posts[1]['faktnr'], 'the rest has no invoice number');
        $this->assertSame('0', (string)$posts[1]['udlignet'], 'the rest stays open');
    }

    public function test_a_plain_payment_is_split_as_before(): void
    {
        $post = self::payment('Indbetaling 42');

        $res = self::splitTo($post, '-250,00');

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page stopped:\n" . substr($res['stdout'], 0, 2000));

        $posts = self::postsOf($post);
        $this->assertCount(2, $posts);
        $this->assertEqualsWithDelta(-250.00, (float)$posts[0]['amount'], 0.001);
        $this->assertEqualsWithDelta(-750.00, (float)$posts[1]['amount'], 0.001);
        $this->assertSame('Indbetaling 42', $posts[1]['beskrivelse']);
        $this->assertEqualsWithDelta(-1000.00, self::sumOf($posts, 'amount'), 0.001, 'the split keeps the total');
    }

    public function test_the_rest_keeps_text_and_project_unchanged_on_a_latin9_installation(): void
    {
        $post = self::payment("10×² O'Brien", 'PÃ©');

        $res = self::splitTo($post, '-600,00', 'LATIN9');

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page stopped:\n" . substr($res['stdout'], 0, 2000));
        $posts = self::postsOf($post);
        $this->assertCount(2, $posts, 'the rest is written as a new open post');
        foreach ($posts as $i => $row) {
            $this->assertSame(bin2hex("10×² O'Brien"), bin2hex($row['beskrivelse']), "post $i keeps the text byte for byte");
            $this->assertSame(bin2hex('PÃ©'), bin2hex($row['projekt']), "post $i keeps the project byte for byte");
        }
        $this->assertEqualsWithDelta(-400.00, (float)$posts[1]['amount'], 0.001);
    }
}
