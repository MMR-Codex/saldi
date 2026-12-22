<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/std_func.php';
require_once __DIR__ . '/../../sager/sagerIncludes/bilagRequest.php';

/**
 * The request helpers of the Sager voucher pages (sager/sagerIncludes/bilagRequest.php) that decide which posted files
 * and which forms a save sees (SST-1076, CodeRabbit on #1298).
 *
 * History:
 * 20261222 CL/SZ SST-1076 Created: the posted files by their own keys, a nested file entry, and whole-digit form ids.
 */
final class sagerBilagRequest extends TestCase
{
    public function testThePostedFilesAreListedByTheirOwnKeys(): void
    {
        // uploadedfile[0] and uploadedfile[4]: PHP keeps both keys, so counting from 0 would miss the second file
        $lister = bilagRequestUploadLists(array(
            'name' => array(0 => 'ok.pdf', 4 => 'skript.php'),
            'tmp_name' => array(0 => '/tmp/a', 4 => '/tmp/b'),
        ));
        $this->assertSame(array('name' => array('ok.pdf', 'skript.php'), 'tmp_name' => array('/tmp/a', '/tmp/b')), $lister);
    }

    public function testAFlatPostIsListedAsItCame(): void
    {
        $lister = bilagRequestUploadLists(array('name' => array('a.pdf', 'b.pdf'), 'tmp_name' => array('/tmp/a', '/tmp/b')));
        $this->assertSame(array('name' => array('a.pdf', 'b.pdf'), 'tmp_name' => array('/tmp/a', '/tmp/b')), $lister);
        $this->assertSame(array('name' => array(), 'tmp_name' => array()), bilagRequestUploadLists(array()));
    }

    public function testANestedFileEntryRefusesThePost(): void
    {
        // uploadedfile[1][0] arrives as a list: the whole post is refused, so the PDF beside it is not stored alone
        $this->assertNull(bilagRequestUploadLists(array(
            'name' => array(0 => 'ok.pdf', 1 => array(0 => 'side.phtml')),
            'tmp_name' => array(0 => '/tmp/a', 1 => array(0 => '/tmp/b')),
        )));
    }

    public function testAFormIdMustBeWholeDigits(): void
    {
        $skemaer = bilagRequestSkemaer(array(
            'tjekskema' => array(0 => '12', 1 => '12abc', 2 => '0', 3 => ' 7 ', 4 => array('3')),
            'skemavalg' => array(0 => 'on', 1 => 'on', 2 => 'on', 3 => 'off', 4 => 'on'),
        ));
        $this->assertSame(array(array('id' => 12, 'valg' => 'on'), array('id' => 7, 'valg' => 'off')), $skemaer);
    }
}
