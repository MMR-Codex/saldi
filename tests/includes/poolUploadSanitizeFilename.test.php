<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// 20261219 CL/SS MB-253 Created. poolUploadSanitizeFilename() removes a scanner's encoded prefix (_UTF-8_Q_, _ISO-8859-1_Q_)
//                and nothing else: before, a plain leading «Q» went too (Quote Telia was stored as uote_Telia).

require_once __DIR__ . '/../../includes/docsIncludes/poolUpload.php';

final class poolUploadSanitizeFilename extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function namesStartingWithQ(): array
    {
        return [
            'Quote Telia' => ['Quote Telia', 'Quote_Telia'],
            'quarterly report' => ['quarterly report', 'quarterly_report'],
            'Q3 faktura' => ['Q3 faktura', 'Q3_faktura'],
            'Qvist ApS' => ['Qvist ApS', 'Qvist_ApS'],
            'a lone Q' => ['Q', 'Q'],
        ];
    }

    #[DataProvider('namesStartingWithQ')]
    public function test_a_name_starting_with_q_keeps_its_first_letter(string $name, string $stored): void
    {
        $this->assertSame($stored, \poolUploadSanitizeFilename($name));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function scannerPrefixes(): array
    {
        return [
            '_UTF-8_Q_' => ['_UTF-8_Q_scan0001', 'scan0001'],
            '__UTF-8_Q_' => ['__UTF-8_Q_scan0001', 'scan0001'],
            'UTF-8_Q_ without underscore in front' => ['UTF-8_Q_scan0001', 'scan0001'],
            '_ISO-8859-1_Q_' => ['_ISO-8859-1_Q_bilag', 'bilag'],
            'lower case' => ['_utf-8_q_Quote Telia', 'Quote_Telia'],
        ];
    }

    #[DataProvider('scannerPrefixes')]
    public function test_a_scanners_encoded_prefix_is_still_removed(string $name, string $stored): void
    {
        $this->assertSame($stored, \poolUploadSanitizeFilename($name));
    }
}
