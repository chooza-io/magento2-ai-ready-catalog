<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Scan;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * The scan's tables: items, issues and the report rows (one per parent product and store view).
 */
class ItemStore
{
    public const ITEMS = 'chooza_arc_item';
    public const ISSUES = 'chooza_arc_issue';
    public const PRODUCTS = 'chooza_arc_product';
    /** Statuses saved as issues. */
    public const ISSUE_STATUSES = ['fail', 'attention', 'unknown'];

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var Json
     */
    private $json;

    /**
     * @param ResourceConnection $resource Database.
     * @param Json $json JSON.
     */
    public function __construct(ResourceConnection $resource, Json $json)
    {
        $this->resource = $resource;
        $this->json = $json;
    }

    /**
     * The database connection.
     *
     * @return AdapterInterface
     */
    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * A table's full name.
     *
     * @param string $name Table.
     * @return string
     */
    public function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Saves one parent product's items and its report row.
     *
     * @param int $run Run.
     * @param int $storeId Store view.
     * @param int $parentId Parent product.
     * @param string $sku Parent SKU.
     * @param string $name Parent name.
     * @param array $items List of ['item' => ..., 'sku' => ..., 'facts' => ...].
     * @return void
     */
    public function addProduct(int $run, int $storeId, int $parentId, string $sku, string $name, array $items): void
    {
        $rows = [];
        foreach ($items as $entry) {
            $rows[] = [
                'run_id' => $run,
                'store_id' => $storeId,
                'product_id' => (int) $entry['item']['id'],
                'parent_id' => $parentId,
                'sku' => mb_substr((string) ($entry['sku'] ?? ''), 0, 64),
                'item' => $this->json->serialize($entry['item']),
                'facts' => $this->json->serialize($entry['facts']),
            ];
        }
        if ($rows !== []) {
            $this->connection()->insertMultiple($this->table(self::ITEMS), $rows);
        }
        $this->connection()->insert($this->table(self::PRODUCTS), [
            'run_id' => $run,
            'store_id' => $storeId,
            'parent_id' => $parentId,
            'sku' => mb_substr($sku, 0, 64),
            'name' => mb_substr($name, 0, 255),
            'items' => count($rows),
        ]);
    }

    /**
     * Saved facts of one store view, in catalog order, a page at a time.
     *
     * @param int $run Run.
     * @param int $storeId Store view.
     * @return \Generator
     */
    public function facts(int $run, int $storeId): \Generator
    {
        $after = 0;
        do {
            $rows = $this->connection()->fetchPairs(
                $this->connection()->select()
                    ->from($this->table(self::ITEMS), ['item_id', 'facts'])
                    ->where('run_id = ?', $run)
                    ->where('store_id = ?', $storeId)
                    ->where('item_id > ?', $after)
                    ->order('item_id ASC')
                    ->limit(2000)
            );
            foreach ($rows as $id => $facts) {
                $after = (int) $id;
                $decoded = $this->json->unserialize((string) $facts);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        } while (count($rows) === 2000);
    }

    /**
     * Items to score after a cursor.
     *
     * @param int $run Run.
     * @param int $after Last item id scored.
     * @param int $limit Batch size.
     * @return array
     */
    public function itemsAfter(int $run, int $after, int $limit): array
    {
        return $this->connection()->fetchAll(
            $this->connection()->select()
                ->from($this->table(self::ITEMS), ['item_id', 'store_id', 'product_id', 'parent_id', 'item'])
                ->where('run_id = ?', $run)
                ->where('item_id > ?', $after)
                ->order('item_id ASC')
                ->limit($limit)
        );
    }

    /**
     * Items of some parent products in a run (for a rescan).
     *
     * @param int $run Run.
     * @param array $parentIds Parent products.
     * @return array
     */
    public function itemsOf(int $run, array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }
        return $this->connection()->fetchAll(
            $this->connection()->select()
                ->from($this->table(self::ITEMS), ['item_id', 'store_id', 'product_id', 'parent_id', 'item'])
                ->where('run_id = ?', $run)
                ->where('parent_id IN (?)', array_map('intval', $parentIds))
                ->order('item_id ASC')
        );
    }

    /**
     * Saves an item's result and its issues.
     *
     * @param int $run Run.
     * @param array $row The item row (item_id, store_id, product_id, parent_id).
     * @param array $result From the evaluator: statuses and rawScore.
     * @return void
     */
    public function saveResult(int $run, array $row, array $result): void
    {
        $applicable = 0;
        $checked = 0;
        $issues = [];
        foreach ($result['statuses'] as $ruleId => $status) {
            if ($status !== 'na') {
                ++$applicable;
                if ($status !== 'unknown') {
                    ++$checked;
                }
            }
            if (in_array($status, self::ISSUE_STATUSES, true)) {
                $issues[] = [
                    'run_id' => $run,
                    'store_id' => (int) $row['store_id'],
                    'product_id' => (int) $row['product_id'],
                    'parent_id' => (int) $row['parent_id'],
                    'rule_id' => (string) $ruleId,
                    'status' => (string) $status,
                ];
            }
        }
        $this->connection()->update(
            $this->table(self::ITEMS),
            [
                'score' => $result['rawScore'] === null ? null : round((float) $result['rawScore'], 4),
                'checked' => $checked,
                'applicable' => $applicable,
                'statuses' => $this->json->serialize($result['statuses']),
            ],
            ['item_id = ?' => (int) $row['item_id']]
        );
        if ($issues !== []) {
            $this->connection()->insertMultiple($this->table(self::ISSUES), $issues);
        }
    }

    /**
     * Fills the report rows' scores and issue lists from the items (all, or some parents).
     *
     * @param int $run Run.
     * @param array|null $parentIds Only these parents (null: every product of the run).
     * @return void
     */
    public function summarise(int $run, ?array $parentIds = null): void
    {
        $db = $this->connection();
        $only = $parentIds === null ? '' : $db->quoteInto(' AND parent_id IN (?)', array_map('intval', $parentIds));
        $products = $this->table(self::PRODUCTS);
        $scores = $db->select()
            ->from($this->table(self::ITEMS), ['store_id', 'parent_id', 'score' => new Expression('AVG(score)')])
            ->where('run_id = ?', $run)
            ->where('score IS NOT NULL' . $only)
            ->group(['store_id', 'parent_id']);
        $issues = $db->select()
            ->from($this->table(self::ISSUES), [
                'store_id',
                'parent_id',
                'issue_count' => new Expression('COUNT(DISTINCT rule_id)'),
                'issue_rules' => new Expression(
                    "CONCAT(',', GROUP_CONCAT(DISTINCT rule_id ORDER BY rule_id SEPARATOR ','), ',')"
                ),
            ])
            ->where('run_id = ?', $run)
            ->where("status IN ('fail', 'attention')" . $only)
            ->group(['store_id', 'parent_id']);
        $reset = ['score' => null, 'issue_count' => 0, 'issue_rules' => ''];
        $where = ['run_id = ?' => $run];
        if ($parentIds !== null) {
            $where['parent_id IN (?)'] = array_map('intval', $parentIds);
        }
        $db->update($products, $reset, $where);
        $db->query($db->updateFromSelect(
            $db->select()->join(
                ['s' => $scores],
                'p.store_id = s.store_id AND p.parent_id = s.parent_id',
                ['score' => new Expression('ROUND(s.score, 2)')]
            )->where('p.run_id = ?', $run),
            ['p' => $products]
        ));
        $db->query($db->updateFromSelect(
            $db->select()->join(
                ['i' => $issues],
                'p.store_id = i.store_id AND p.parent_id = i.parent_id',
                ['issue_count' => 'i.issue_count', 'issue_rules' => 'i.issue_rules']
            )->where('p.run_id = ?', $run),
            ['p' => $products]
        ));
    }

    /**
     * Removes some parent products from a run (before they are scanned again).
     *
     * @param int $run Run.
     * @param array $parentIds Parent products.
     * @return void
     */
    public function removeProducts(int $run, array $parentIds): void
    {
        if ($parentIds === []) {
            return;
        }
        $where = ['run_id = ?' => $run, 'parent_id IN (?)' => array_map('intval', $parentIds)];
        foreach ([self::ITEMS, self::ISSUES, self::PRODUCTS] as $table) {
            $this->connection()->delete($this->table($table), $where);
        }
    }

    /**
     * Keeps one run and removes every other.
     *
     * @param int $run The run to keep (0 removes everything).
     * @return void
     */
    public function keepOnly(int $run): void
    {
        foreach ([self::ITEMS, self::ISSUES, self::PRODUCTS] as $table) {
            $this->connection()->delete($this->table($table), ['run_id <> ?' => $run]);
        }
    }
}
