<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\ResourceModel\Report\Grid;

use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface as FetchStrategy;
use Magento\Framework\Data\Collection\EntityFactoryInterface as EntityFactory;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\FlagManager;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Psr\Log\LoggerInterface as Logger;

/**
 * The report grid's rows: parent products of the current scan, one per store view. The
 * "Issue" filter matches products with that rule failing or needing attention.
 */
class Collection extends SearchResult
{
    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @param EntityFactory $entityFactory Entities.
     * @param Logger $logger Logger.
     * @param FetchStrategy $fetchStrategy Fetching.
     * @param EventManager $eventManager Events.
     * @param FlagManager $flags Saved scan state.
     * @param string $mainTable Table.
     * @param string|null $resourceModel Resource model.
     * @param string|null $identifierName Id field.
     * @param string|null $connectionName Connection.
     */
    public function __construct(
        EntityFactory $entityFactory,
        Logger $logger,
        FetchStrategy $fetchStrategy,
        EventManager $eventManager,
        FlagManager $flags,
        $mainTable = 'chooza_arc_product',
        $resourceModel = null,
        $identifierName = 'row_id',
        $connectionName = null
    ) {
        $this->flags = $flags;
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    /**
     * Only the current (finished) scan.
     *
     * @return $this
     */
    protected function _initSelect()
    {
        parent::_initSelect();
        $state = $this->flags->getFlagData(Scanner::STATE_FLAG);
        $run = is_array($state) ? (int) ($state['current'] ?? 0) : 0;
        $this->getSelect()->where('main_table.run_id = ?', $run);
        return $this;
    }

    /**
     * The issue filter matches a rule inside the ",rule,rule," list.
     *
     * @param string|array $field Field.
     * @param null|string|array $condition Condition.
     * @return $this
     */
    public function addFieldToFilter($field, $condition = null)
    {
        if ($field === 'issue_rules' && is_array($condition) && isset($condition['eq'])) {
            $rule = preg_replace('/[^a-z0-9_]/', '', (string) $condition['eq']);
            return parent::addFieldToFilter('issue_rules', ['like' => '%,' . $rule . ',%']);
        }
        return parent::addFieldToFilter($field, $condition);
    }
}
