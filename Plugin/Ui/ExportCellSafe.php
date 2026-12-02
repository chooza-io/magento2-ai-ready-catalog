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
use Magento\Framework\App\RequestInterface;
use Magento\Ui\Model\Export\MetadataProvider;

/**
 * The product data report's Export: a cell that a spreadsheet would read as a formula gets a
 * leading apostrophe. Product names come from the catalog, and Magento's own export escapes
 * only "=", "+" and "-" (not "@", a tab or a carriage return). Other grids are left alone.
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
     * @param RequestInterface $request The export request (it names the grid).
     * @param CsvCell $cell Cell escaping.
     */
    public function __construct(RequestInterface $request, CsvCell $cell)
    {
        $this->request = $request;
        $this->cell = $cell;
    }

    /**
     * Escapes each cell of a row of the report's export.
     *
     * @param MetadataProvider $subject Magento's export row builder.
     * @param array $result The row's cells.
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetRowData(MetadataProvider $subject, array $result): array
    {
        if ((string) $this->request->getParam('namespace') !== self::GRID) {
            return $result;
        }
        return array_map([$this->cell, 'safe'], $result);
    }
}
