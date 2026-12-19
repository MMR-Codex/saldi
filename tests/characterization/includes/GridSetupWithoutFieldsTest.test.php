<?php
// 20261219 CL/MMR SST-1200 A stored column setup whose rows carry no usable 'field' is treated as empty.
//                 The code's default columns show, and the load does not store an all-hidden setup.
//                 Every grid implementation is covered, because the functions are duplicated.

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// The implementations define these functions under the same names, so every case is loaded in its own process.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GridSetupWithoutFieldsTest extends TestCase
{
    /**
     * Every grid implementation that has its own copy of the setup functions.
     *
     * @return array<string, array{0: string}>
     */
    public static function implementationProvider(): array
    {
        return array(
            'grid' => array('includes/grid.php'),
            'customer orders' => array('includes/orderFuncIncludes/grid_order.php'),
            'supplier orders' => array('includes/kreditorOrderFuncIncludes/creditor_orderlist_grid.php'),
        );
    }

    /**
     * Every implementation combined with every setup without field names.
     *
     * @return array<string, array{0: string, 1: array}>
     */
    public static function implementationAndSetupProvider(): array
    {
        $cases = array();
        foreach (self::implementationProvider() as $implementation => $path) {
            foreach (self::setupsWithoutFields() as $setupName => $setup) {
                $cases[$implementation . ': ' . $setupName] = array($path[0], $setup[0]);
            }
        }
        return $cases;
    }

    /**
     * Loads one grid implementation.
     *
     * @param string $relativePath The implementation to load, relative to the repo root.
     * @return void
     */
    private function loadImplementation($relativePath)
    {
        require_once dirname(__DIR__, 3) . '/' . $relativePath;
    }

    private function codeColumns()
    {
        return array(
            array('field' => 'varenr', 'headerName' => 'Varenr.', 'width' => 1, 'align' => 'left', 'hidden' => false),
            array('field' => 'beskrivelse', 'headerName' => 'Beskrivelse', 'width' => 3, 'align' => 'left', 'hidden' => false),
            array('field' => 'intern', 'headerName' => 'Intern', 'width' => 1, 'align' => 'left', 'hidden' => true),
        );
    }

    /**
     * Setups with rows but no usable field name, as damaged or externally inserted data can leave them.
     *
     * @return array<string, array{0: array}>
     */
    public static function setupsWithoutFields(): array
    {
        return array(
            'a bare number'            => array(array(1)),
            'a row with only a width'  => array(array(array('width' => 2))),
            'an empty field'           => array(array(array('field' => '', 'width' => 2))),
            'a string row'             => array(array('varenr')),
            'a null row'               => array(array(null)),
            'a field that is an array' => array(array(array('field' => array('varenr')))),
        );
    }

    #[DataProvider('implementationAndSetupProvider')]
    public function testASetupWithoutFieldNamesIsNotALegacySetup($relativePath, array $setup): void
    {
        $this->loadImplementation($relativePath);
        self::assertFalse(grid_setup_is_legacy($setup), 'nothing in it can be normalised, so the load writes nothing');
    }

    #[DataProvider('implementationAndSetupProvider')]
    public function testASetupWithoutFieldNamesShowsTheCodeDefaults($relativePath, array $setup): void
    {
        $this->loadImplementation($relativePath);
        self::assertSame(
            array_column(merge_column_setup(array(), $this->codeColumns()), 'field'),
            array_column(merge_column_setup($setup, $this->codeColumns()), 'field')
        );
        self::assertSame(array('varenr', 'beskrivelse'), array_column(merge_column_setup($setup, $this->codeColumns()), 'field'));
    }

    #[DataProvider('implementationProvider')]
    public function testRowsWithoutFieldNamesDoNotCountNextToALegacyRow($relativePath): void
    {
        $this->loadImplementation($relativePath);

        $setup = array(1, array('visible' => true), array('field' => 'varenr', 'width' => 2));

        self::assertTrue(grid_setup_is_legacy($setup), 'the one real row predates the flags');
        self::assertSame(array('varenr'), array_column(merge_column_setup($setup, $this->codeColumns()), 'field'));
    }

    #[DataProvider('implementationProvider')]
    public function testRowsWithoutFieldNamesDoNotCountNextToACurrentRow($relativePath): void
    {
        $this->loadImplementation($relativePath);

        $setup = array(1, array('field' => 'beskrivelse', 'visible' => true, 'width' => 2));

        self::assertFalse(grid_setup_is_legacy($setup));
        self::assertSame(array('beskrivelse', 'varenr'), array_column(merge_column_setup($setup, $this->codeColumns()), 'field'));
    }
}
