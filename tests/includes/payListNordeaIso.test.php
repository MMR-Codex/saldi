<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/payListNordeaIso.php';
require_once __DIR__ . '/../../includes/payListFunc.php';

/**
 * «Nordea (ISO 20022)» on Betalingslister writes a pain.001.001.03 file for Nordea Business (SST-749), in place of
 * the old UTF file Nordea retires at the end of 2026, after Nordea's Corporate Access guide. The list here is made up,
 * in the shape of a real settlement list: 182 domestic DKK transfers from one account on one date, recipient names
 * with æ, ø and å, and «Afr: …» texts.
 */
final class payListNordeaIso extends TestCase
{
    private const NS = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03';
    private const SENDER = ['name' => 'Loppemarked ÆØÅ A/S', 'agreement' => '9600158260', 'signer' => '1234567890123'];

    /**
     * @return list<array<string, mixed>>
     */
    private function settlementList(): array
    {
        $names = ['Søren Ærø', 'Åse Østergård', 'Jens Hansen', 'Bjørn & Co ApS', 'Mette <Larsen>'];
        $lines = [];
        for ($i = 1; $i <= 182; $i++) {
            $lines[] = [
                'id' => 1000 + $i,
                'bet_type' => 'ERH356',
                'fra_kto' => '20000810494433',
                'egen_ref' => "Afr: $i - " . $names[$i % 5],
                'til_kto' => sprintf('%04d%010d', 1000 + $i, 123456 + $i),
                'modt_navn' => $names[$i % 5] . " $i",
                'kort_ref' => "Afr: $i 1-7-2026 -",
                'belob_cents' => 100000 + $i * 2317,
                'betalingsdato' => '2026-08-14',
                'valuta' => 'DKK',
            ];
        }
        return $lines;
    }

    private function load(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'The file is well-formed XML');
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('p', self::NS);
        return $xpath;
    }

    public function testIbanCheckDigitsMatchNordeasExamples(): void
    {
        $this->assertSame('DK5000400440116243', nordeaIsoIban('00400440116243'));
        $this->assertSame('DK6120000810494433', nordeaIsoIban('20000810494433'));
        $this->assertSame('DK2220004371257077', nordeaIsoIban('20004371257077'));
    }

    public function testOwnAccountIsPaddedButARecipientAccountMustHaveAll14Digits(): void
    {
        $this->assertSame('20000000123456', nordeaIsoBban('2000123456'));
        $this->assertSame('20000810494433', nordeaIsoBban('2000-0810 494433'));
        $this->assertNull(nordeaIsoBban('NO123'));
        $this->assertNull(nordeaIsoBban('123456789012345'));
        $this->assertNull(nordeaIsoBban(''));
        $this->assertSame('20000810494433', nordeaIsoBban('20000810494433', true));
        $this->assertNull(nordeaIsoBban('2000081049443', true), 'A digit short is a typo, not a short account number');
    }

    public function testSettlementListGivesTheSamePaymentsAndTotal(): void
    {
        $lines = $this->settlementList();
        $expectedCents = array_sum(array_column($lines, 'belob_cents'));
        $result = nordeaIsoBuild(self::SENDER, $lines, 'SALDI-1-7-20261221093000', '2026-12-21T09:30:00');
        $this->assertSame([], $result['errors']);
        $x = $this->load($result['xml']);

        $this->assertSame('182', $x->evaluate('string(/p:Document/p:CstmrCdtTrfInitn/p:GrpHdr/p:NbOfTxs)'));
        $this->assertSame(182, (int)$x->evaluate('count(//p:CdtTrfTxInf)'));
        $total = 0;
        foreach ($x->query('//p:CdtTrfTxInf/p:Amt/p:InstdAmt') as $amount) {
            $this->assertSame('DKK', $amount->getAttribute('Ccy'));
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $amount->textContent);
            $total += (int)str_replace('.', '', $amount->textContent);
        }
        $this->assertSame($expectedCents, $total, 'The file carries every øre of the list');
        $this->assertSame(sprintf('%d.%02d', intdiv($expectedCents, 100), $expectedCents % 100), $x->evaluate('string(//p:GrpHdr/p:CtrlSum)'));

        // One account and one date: one payment block, from Nordea.
        $this->assertSame(1, (int)$x->evaluate('count(//p:PmtInf)'));
        $this->assertSame('2026-08-14', $x->evaluate('string(//p:PmtInf/p:ReqdExctnDt)'));
        $this->assertSame('DK6120000810494433', $x->evaluate('string(//p:PmtInf/p:DbtrAcct/p:Id/p:IBAN)'));
        $this->assertSame('NDEADKKK', $x->evaluate('string(//p:PmtInf/p:DbtrAgt/p:FinInstnId/p:BIC)'));
        $this->assertSame('SUPP', $x->evaluate('string(//p:PmtInf/p:PmtTpInf/p:CtgyPurp/p:Cd)'));
    }

    public function testTheFileCarriesTheSignerIdAndTheAgreementNumber(): void
    {
        $x = $this->load(nordeaIsoBuild(self::SENDER, array_slice($this->settlementList(), 0, 1), 'M1', '2026-12-21T09:30:00')['xml']);

        $this->assertSame('1234567890123', $x->evaluate('string(//p:GrpHdr/p:InitgPty/p:Id/p:OrgId/p:Othr[p:SchmeNm/p:Cd="CUST"]/p:Id)'));
        $this->assertSame('9600158260', $x->evaluate('string(//p:PmtInf/p:Dbtr/p:Id/p:OrgId/p:Othr[p:SchmeNm/p:Cd="BANK"]/p:Id)'));
        $this->assertSame('Loppemarked ÆØÅ A/S', $x->evaluate('string(//p:PmtInf/p:Dbtr/p:Nm)'));
    }

    public function testWithoutAgreementNumberOrSignerIdNoFileIsMade(): void
    {
        $lines = array_slice($this->settlementList(), 0, 1);
        $result = nordeaIsoBuild(['name' => 'X', 'agreement' => '1234567', 'signer' => ' '], $lines, 'M1', '2026-12-21T09:30:00');

        $this->assertNull($result['xml']);
        $this->assertSame([
            ['line' => 0, 'code' => 'agreement', 'value' => '1234567'],
            ['line' => 0, 'code' => 'signer', 'value' => ''],
        ], $result['errors']);
    }

    public function testEachTransferKeepsItsRecipientTextAndReference(): void
    {
        $x = $this->load(nordeaIsoBuild(self::SENDER, $this->settlementList(), 'M1', '2026-12-21T09:30:00')['xml']);
        $first = $x->query('//p:CdtTrfTxInf')->item(0);

        $this->assertSame('Åse Østergård 1', $x->evaluate('string(p:Cdtr/p:Nm)', $first));
        $this->assertSame(nordeaIsoIban('10010000123457'), $x->evaluate('string(p:CdtrAcct/p:Id/p:IBAN)', $first));
        $this->assertSame('Afr: 1 1-7-2026 -', $x->evaluate('string(p:RmtInf/p:Ustrd)', $first));
        $this->assertSame('Afr: 1 - Åse Østergård', $x->evaluate('string(p:PmtId/p:EndToEndId)', $first));
        $this->assertSame('1001', $x->evaluate('string(p:PmtId/p:InstrId)', $first));
        // «&» and «<» in names arrive as text, not as broken XML.
        $this->assertSame(1, (int)$x->evaluate("count(//p:Cdtr/p:Nm[.='Bjørn & Co ApS 3'])"));
        $this->assertSame(1, (int)$x->evaluate("count(//p:Cdtr/p:Nm[.='Mette <Larsen> 4'])"));
    }

    public function testFiCardsGoToTheCreditorNumberWithCardTypeAndPaymentId(): void
    {
        $base = $this->settlementList()[0];
        $lines = [
            ['bet_type' => 'ERH351', 'til_kto' => '82859314', 'kort_ref' => '1167582525', 'modt_navn' => 'FI 71'] + $base,
            ['bet_type' => 'ERH357', 'til_kto' => '240826', 'kort_ref' => 'Kontingent 2027', 'modt_navn' => 'FI 73'] + $base,
            ['bet_type' => 'SDCK075', 'til_kto' => '80268556', 'kort_ref' => '0000001167582525', 'modt_navn' => 'FI 75'] + $base,
        ];
        $result = nordeaIsoBuild(self::SENDER, $lines, 'M1', '2026-12-21T09:30:00');
        $this->assertSame([], $result['errors']);
        $x = $this->load($result['xml']);
        [$fik71, $fik73, $fik75] = iterator_to_array($x->query('//p:CdtTrfTxInf'));

        $this->assertSame('82859314', $x->evaluate('string(p:CdtrAcct/p:Id/p:Othr/p:Id)', $fik71));
        $this->assertSame('OCR', $x->evaluate('string(p:CdtrAcct/p:Id/p:Othr/p:SchmeNm/p:Prtry)', $fik71));
        $this->assertSame('71/000001167582525', $x->evaluate('string(p:RmtInf/p:Strd/p:CdtrRefInf/p:Ref)', $fik71), 'The payment ID is padded to 15 digits');
        $this->assertSame('SCOR', $x->evaluate('string(p:RmtInf/p:Strd/p:CdtrRefInf/p:Tp/p:CdOrPrtry/p:Cd)', $fik71));
        $this->assertSame(0, (int)$x->evaluate('count(p:RmtInf/p:Ustrd)', $fik71), '+71 carries no text');

        $this->assertSame('00240826', $x->evaluate('string(p:CdtrAcct/p:Id/p:Othr/p:Id)', $fik73), 'The creditor number is padded to 8 digits');
        $this->assertSame('73', $x->evaluate('string(p:RmtInf/p:Strd/p:CdtrRefInf/p:Ref)', $fik73));
        $this->assertSame('Kontingent 2027', $x->evaluate('string(p:RmtInf/p:Ustrd)', $fik73));

        $this->assertSame('75/0000001167582525', $x->evaluate('string(p:RmtInf/p:Strd/p:CdtrRefInf/p:Ref)', $fik75));
        $this->assertSame(0, (int)$x->evaluate('count(.//p:IBAN)', $fik75));
    }

    public function testLongTextsAreCutToNordeasLengths(): void
    {
        $line = $this->settlementList()[0];
        $line['modt_navn'] = str_repeat('Æ', 50);
        $line['kort_ref'] = str_repeat('ø', 200);
        $line['egen_ref'] = '';
        $x = $this->load(nordeaIsoBuild(self::SENDER, [$line], 'M1', '2026-12-21T09:30:00')['xml']);

        $this->assertSame(str_repeat('Æ', 35), $x->evaluate('string(//p:Cdtr/p:Nm)'));
        $this->assertSame(str_repeat('ø', 140), $x->evaluate('string(//p:RmtInf/p:Ustrd)'));
        $this->assertSame('1001', $x->evaluate('string(//p:PmtId/p:EndToEndId)'), 'Without an own reference the line id is used');
    }

    public function testDifferentDatesAndAccountsGetTheirOwnBlocks(): void
    {
        $lines = array_slice($this->settlementList(), 0, 4);
        $lines[1]['betalingsdato'] = '2026-08-15';
        $lines[2]['fra_kto'] = '20004371257077';
        $x = $this->load(nordeaIsoBuild(self::SENDER, $lines, 'M1', '2026-12-21T09:30:00')['xml']);

        $this->assertSame(3, (int)$x->evaluate('count(//p:PmtInf)'));
        $this->assertSame('2', $x->evaluate('string(//p:PmtInf[1]/p:NbOfTxs)'));
        $this->assertSame('4', $x->evaluate('string(//p:GrpHdr/p:NbOfTxs)'));
    }

    public function testLinesNordeaCannotTakeAreRefusedAndNoFileIsMade(): void
    {
        $lines = array_slice($this->settlementList(), 0, 12);
        $lines[1]['bet_type'] = 'ERH352';
        $lines[2]['til_kto'] = 'NO98765';
        $lines[3]['valuta'] = 'EUR';
        $lines[4]['belob_cents'] = 0;
        $lines[5]['fra_kto'] = '';
        $lines[6]['modt_navn'] = '  ';
        $lines[7]['bet_type'] = 'ERH354';
        $lines[8]['bet_type'] = 'ERH400';
        $lines[9]['til_kto'] = '2000081049443';
        $lines[10] = ['bet_type' => 'ERH351', 'til_kto' => '123456789', 'kort_ref' => '12345678901234567'] + $lines[10];
        $lines[11] = ['bet_type' => 'ERH358', 'til_kto' => '80268556', 'kort_ref' => ''] + $lines[11];
        $result = nordeaIsoBuild(self::SENDER, $lines, 'M1', '2026-12-21T09:30:00');

        $this->assertNull($result['xml']);
        $this->assertSame([
            ['line' => 2, 'code' => 'type', 'value' => 'ERH352'],
            ['line' => 3, 'code' => 'to_account', 'value' => 'NO98765'],
            ['line' => 4, 'code' => 'currency', 'value' => 'EUR'],
            ['line' => 5, 'code' => 'amount', 'value' => '0,00'],
            ['line' => 6, 'code' => 'from_account', 'value' => ''],
            ['line' => 7, 'code' => 'name', 'value' => ''],
            ['line' => 8, 'code' => 'type', 'value' => 'ERH354'],
            ['line' => 9, 'code' => 'type', 'value' => 'ERH400'],
            ['line' => 10, 'code' => 'to_account', 'value' => '2000081049443'],
            ['line' => 11, 'code' => 'creditor', 'value' => '123456789'],
            ['line' => 11, 'code' => 'payment_id', 'value' => '12345678901234567'],
            ['line' => 12, 'code' => 'payment_id', 'value' => ''],
        ], $result['errors']);
    }

    public function testCompanyWithoutANameStillGetsAFileWithoutEmptyNames(): void
    {
        $sender = ['name' => ''] + self::SENDER;
        $x = $this->load(nordeaIsoBuild($sender, array_slice($this->settlementList(), 0, 2), 'M1', '2026-12-21T09:30:00')['xml']);

        $this->assertSame(0, (int)$x->evaluate('count(//p:Nm[.=""])'), 'An empty <Nm> is not allowed by the schema');
        $this->assertSame(0, (int)$x->evaluate('count(//p:GrpHdr/p:InitgPty/p:Nm)'));
        $this->assertSame(2, (int)$x->evaluate('count(//p:CdtTrfTxInf)'));
    }

    public function testFiPaymentIdsMustPassTheirCheckDigit(): void
    {
        // Nordea's own example IDs pass; a digit off does not.
        $this->assertTrue(nordeaIsoCheckDigitOk('000001167582525'));
        $this->assertTrue(nordeaIsoCheckDigitOk('0000001167582525'));
        $this->assertTrue(nordeaIsoCheckDigitOk('0018714806040826'));
        $this->assertFalse(nordeaIsoCheckDigitOk('000000000000001'));
        $this->assertFalse(nordeaIsoCheckDigitOk('000001167582526'));

        $base = $this->settlementList()[0];
        $lines = [
            ['bet_type' => 'ERH351', 'til_kto' => '82859314', 'kort_ref' => '000001167582526'] + $base,
            ['bet_type' => 'ERH358', 'til_kto' => '80268556', 'kort_ref' => '0000001167582525'] + $base,
        ];
        $result = nordeaIsoBuild(self::SENDER, $lines, 'M1', '2026-12-21T09:30:00');
        $this->assertNull($result['xml']);
        $this->assertSame([['line' => 1, 'code' => 'payment_id', 'value' => '000001167582526']], $result['errors']);
    }

    public function testAnImpossibleDateIsRefusedNotMovedToAnotherDay(): void
    {
        $this->assertSame('2027-01-05', nordeaIsoDate('05012027'));
        $this->assertSame('2028-02-29', nordeaIsoDate('29022028'));
        $this->assertSame('31022026', nordeaIsoDate('31022026'), 'usdate() would make this 2026-02-28');
        $this->assertSame('05132027', nordeaIsoDate('05132027'), 'usdate() would make this today');
        $this->assertSame('5012027', nordeaIsoDate(' 5012027 '));

        $lines = array_slice($this->settlementList(), 0, 2);
        $lines[1]['betalingsdato'] = nordeaIsoDate('31022026');
        $result = nordeaIsoBuild(self::SENDER, $lines, 'M1', '2026-12-21T09:30:00');
        $this->assertNull($result['xml']);
        $this->assertSame([['line' => 2, 'code' => 'date', 'value' => '31022026']], $result['errors']);
    }

    public function testAnEmptyListMakesNoFile(): void
    {
        $result = nordeaIsoBuild(self::SENDER, [], 'M1', '2026-12-21T09:30:00');
        $this->assertNull($result['xml']);
        $this->assertSame([['line' => 0, 'code' => 'empty', 'value' => '']], $result['errors']);
    }

    public function testCharactersXmlCannotHoldAreDropped(): void
    {
        $line = $this->settlementList()[0];
        $line['modt_navn'] = "A\x01B\x1Fø";
        $line['kort_ref'] = "Afr\x0B 1";
        $x = $this->load(nordeaIsoBuild(self::SENDER, [$line], 'M1', '2026-12-21T09:30:00')['xml']);

        $this->assertSame('ABø', $x->evaluate('string(//p:Cdtr/p:Nm)'));
        $this->assertSame('Afr 1', $x->evaluate('string(//p:RmtInf/p:Ustrd)'));
        $this->assertSame('', nordeaIsoText("\xC3\x28", 35), 'Invalid UTF-8 gives no text, so a name is refused as missing');
    }
}
