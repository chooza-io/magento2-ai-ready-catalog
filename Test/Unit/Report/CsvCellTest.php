<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit\Report;

use Chooza\AiReadyCatalog\Model\Report\CsvCell;
use PHPUnit\Framework\TestCase;

/**
 * A report export cell never starts a spreadsheet formula.
 */
class CsvCellTest extends TestCase
{
    /**
     * @return void
     */
    public function testFormulaStartsAreEscaped(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1"] as $value) {
            $this->assertSame("'" . $value, (new CsvCell())->safe($value), (string) json_encode($value));
        }
    }

    /**
     * @return void
     */
    public function testOtherCellsAreUnchanged(): void
    {
        foreach (['Blue shirt', '', ' =1', "'=1", 42, null] as $value) {
            $this->assertSame($value, (new CsvCell())->safe($value));
        }
    }
}
