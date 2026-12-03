<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit\Report;

use Chooza\AiReadyCatalog\Model\Report\IssueList;
use PHPUnit\Framework\TestCase;

/**
 * The report export shows a product's issues in words.
 */
class IssueListTest extends TestCase
{
    /**
     * @return void
     */
    public function testStoredListBecomesWords(): void
    {
        $labels = ['brand_present' => 'Brand missing', 'gtin_valid' => 'GTIN invalid'];
        $list = new IssueList();
        $this->assertSame('Brand missing, GTIN invalid', $list->words(',brand_present,gtin_valid,', $labels));
        $this->assertSame('Brand missing, new_rule', $list->words(',brand_present,new_rule,', $labels));
        $this->assertSame('', $list->words(',', $labels));
        $this->assertSame('', $list->words(null, $labels));
    }
}
