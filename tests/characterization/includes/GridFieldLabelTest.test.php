<?php
// 20261219 CL/MMR SST-1180 The kolonner editor's «Felt» list shows a column's fieldLabel instead of its key, and the item list's price columns say in their header whether VAT is included without turning an old saved «Salgspris» header into a personal rename.

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type CodeColumn array{
 *     field: string,
 *     headerName: string,
 *     description: string,
 *     width: float,
 *     align: string,
 *     hidden: bool,
 *     customHeaderName: string,
 *     customDescription: string,
 *     fieldLabel?: string,
 *     headerTexts?: list<string>
 * }
 */
// grid.php defines its functions unconditionally, so it is loaded in its own process.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GridFieldLabelTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/includes/grid.php';
    }

    /**
     * A code column as normalize_columns() would leave it.
     *
     * @param string $field The field key.
     * @param string $headerName The header the code shows.
     * @param array{fieldLabel?: string, headerTexts?: list<string>} $options Extra column keys.
     * @return CodeColumn
     */
    private function codeColumn($field, $headerName, $options = array())
    {
        return array_merge(array(
            'field' => $field, 'headerName' => $headerName, 'description' => '',
            'width' => 0.5, 'align' => 'right', 'hidden' => false,
            'customHeaderName' => '', 'customDescription' => '',
        ), $options);
    }

    /**
     * The item list's two price columns as lager/lister/vareliste.php defines them.
     *
     * @return list<CodeColumn>
     */
    private function priceColumns()
    {
        $known = array('Salgspris', 'Sales price');
        return array(
            $this->codeColumn('salgspris', 'Salgspris ekskl. moms', array(
                'fieldLabel' => 'Salgspris ekskl. moms', 'headerTexts' => $known)),
            $this->codeColumn('momspris', 'Salgspris inkl. moms', array(
                'fieldLabel' => 'Salgspris inkl. moms', 'headerTexts' => $known)),
            $this->codeColumn('kostpris', 'Kostpris'),
        );
    }

    /**
     * The editor rows render_columns() prints.
     *
     * @param array $columns The rows to render.
     * @param array $allColumns All code columns.
     * @param array $hiddenColumns Rows the SD-685 normalisation hid.
     * @return string
     */
    private function renderColumns($columns, $allColumns, $hiddenColumns = array())
    {
        ob_start();
        render_columns('varelst1', $columns, $allColumns, $hiddenColumns);
        return ob_get_clean();
    }

    public function testTheFieldListNamesThePriceColumnsAndKeepsTheirKeys(): void
    {
        $html = $this->renderColumns(array(), $this->priceColumns());

        self::assertStringContainsString("<option value='salgspris'>Salgspris ekskl. moms</option>", $html);
        self::assertStringContainsString("<option value='momspris'>Salgspris inkl. moms</option>", $html);
        self::assertStringNotContainsString('>salgspris<', $html, 'the key is no longer what the user reads');
        self::assertStringNotContainsString('>momspris<', $html);
    }

    public function testAColumnWithoutFieldLabelStillShowsItsKey(): void
    {
        $html = $this->renderColumns(array(), $this->priceColumns());

        self::assertStringContainsString("<option value='kostpris'>kostpris</option>", $html);
    }

    public function testTheRowOfAShownColumnPreselectsItsLabel(): void
    {
        $columns = merge_column_setup(array(array('field' => 'momspris', 'visible' => true)), $this->priceColumns());
        $html = $this->renderColumns(array($columns[0]), $this->priceColumns());

        self::assertMatchesRegularExpression(
            "~<select name='rows\[varelst1\]\[1\]\[field\]' class=\"inputbox\">\s*<option value='momspris'>Salgspris inkl\. moms</option>~",
            $html
        );
    }

    public function testARowTheNormalisationHidShowsItsLabel(): void
    {
        $hidden = array(array('field' => 'salgspris', 'visible' => false, 'addedSinceSetup' => true, 'width' => 0.5, 'align' => 'right'));
        $html = $this->renderColumns(array(), $this->priceColumns(), $hidden);

        self::assertMatchesRegularExpression(
            "~<select name='rows\[varelst1\]\[1\]\[field\]' class=\"inputbox\">\s*<option value='salgspris'>Salgspris ekskl\. moms</option>~",
            $html
        );
    }

    public function testAFieldLabelIsEscaped(): void
    {
        $columns = array($this->codeColumn('x', 'X', array('fieldLabel' => "<b>'X'</b>")));
        $html = $this->renderColumns(array(), $columns);

        self::assertStringNotContainsString("<b>'X'</b>", $html);
        self::assertStringContainsString('&lt;b&gt;&#039;X&#039;&lt;/b&gt;', $html);
    }

    public function testAnOldSavedSalgsprisHeaderFollowsTheNewHeader(): void
    {
        $saved = array(
            array('field' => 'salgspris', 'headerName' => 'Salgspris', 'description' => '(ekskl. moms)', 'width' => 0.5, 'align' => 'right'),
            array('field' => 'momspris', 'headerName' => 'Sales price', 'description' => '(incl. VAT)', 'width' => 0.5, 'align' => 'right'),
        );

        $merged = merge_column_setup($saved, $this->priceColumns());

        self::assertSame('Salgspris ekskl. moms', $merged[0]['headerName']);
        self::assertSame('', $merged[0]['customHeaderName'], 'the old code header is not a personal rename');
        self::assertSame('Salgspris inkl. moms', $merged[1]['headerName']);
        self::assertSame('', $merged[1]['customHeaderName']);
        self::assertSame('', $merged[0]['description'], 'the VAT is named once, in the header');
    }

    public function testAPersonalHeaderOnAPriceColumnIsKept(): void
    {
        $saved = array(
            array('field' => 'momspris', 'headerName' => 'Butikspris', 'width' => 0.5, 'align' => 'right'),
            array('field' => 'salgspris', 'customHeaderName' => 'Netto', 'visible' => true),
        );

        $merged = merge_column_setup($saved, $this->priceColumns());

        self::assertSame('Butikspris', $merged[0]['headerName']);
        self::assertSame('Butikspris', $merged[0]['customHeaderName']);
        self::assertSame('Netto', $merged[1]['headerName']);
    }

    public function testTheItemListDefinesThePriceColumnsThisWay(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/lager/lister/vareliste.php');
        foreach (array('salgspris' => '$salesPriceExVat', 'momspris' => '$salesPriceInclVat') as $field => $name) {
            self::assertMatchesRegularExpression(
                '~"field" => "' . $field . '",\s*"headerName" => \\' . $name . ',\s*"fieldLabel" => \\' . $name
                    . ',\s*"headerTexts" => \$salesPriceKnownHeaders,\s*"type"~',
                $source,
                "$field: header and «Felt» label name the VAT, and the old «Salgspris» counts as code text"
            );
        }
    }
}
