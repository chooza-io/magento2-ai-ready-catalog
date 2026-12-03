<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Plugin\Ui;

use Chooza\AiReadyCatalog\Model\Report\CsvCell;
use Chooza\AiReadyCatalog\Model\Report\IssueList;
use Chooza\AiReadyCatalog\Ui\Component\Listing\RuleOptions;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Api\Search\DocumentInterface;
use Magento\Ui\Model\Export\MetadataProvider;

/**
 * The product data report's Export: a cell that a spreadsheet would read as a formula gets a
 * leading apostrophe. Product names come from the catalog, and Magento's own export escapes
 * only "=", "+" and "-" (not "@", a tab or a carriage return). The Issue column is written in
 * words, as the grid shows it. Other grids are left alone.
 */
class ExportCellSafe
{
    /** The report grid's UI component. */
    public const GRID = 'chooza_arc_report_listing';

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var CsvCell
     */
    private $cell;

    /**
     * @var IssueList
     */
    private $issues;

    /**
     * @var RuleOptions
     */
    private $rules;

    /**
     * @param RequestInterface $request The export request (it names the grid).
     * @param CsvCell $cell Cell escaping.
     * @param IssueList $issues Issues in words.
     * @param RuleOptions $rules Rule labels.
     */
    public function __construct(RequestInterface $request, CsvCell $cell, IssueList $issues, RuleOptions $rules)
    {
        $this->request = $request;
        $this->cell = $cell;
        $this->issues = $issues;
        $this->rules = $rules;
    }

    /**
     * Escapes each cell of a row of the report's export.
     *
     * @param MetadataProvider $subject Magento's export row builder.
     * @param array $result The row's cells.
     * @param DocumentInterface $document The row.
     * @param array $fields The columns, in cell order.
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetRowData(
        MetadataProvider $subject,
        array $result,
        DocumentInterface $document,
        $fields
    ): array {
        if ((string) $this->request->getParam('namespace') !== self::GRID) {
            return $result;
        }
        $column = array_search('issue_rules', array_values((array) $fields), true);
        if ($column !== false && array_key_exists($column, $result)) {
            $stored = $document->getCustomAttribute('issue_rules');
            $result[$column] = $this->issues->words(
                $stored ? $stored->getValue() : $result[$column],
                $this->rules->labels()
            );
        }
        return array_map([$this->cell, 'safe'], $result);
    }
}
