<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Report;

use Chooza\AiReadyCatalog\Model\Quality\EvaluatorProvider;
use Chooza\AiReadyCatalog\Model\Scan\ItemStore;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Framework\DB\Sql\Expression;

/**
 * The current scan, summed up per store view. A product's score is the average of its items
 * (variations), and the catalog score the average over products, so variations don't
 * outweigh simple products: the same as the WooCommerce plugin.
 */
class Summary
{
    /**
     * @var ItemStore
     */
    private $store;

    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @var EvaluatorProvider
     */
    private $evaluators;

    /**
     * @param ItemStore $store The scan's tables.
     * @param Scanner $scanner The scan.
     * @param EvaluatorProvider $evaluators The shared rules.
     */
    public function __construct(ItemStore $store, Scanner $scanner, EvaluatorProvider $evaluators)
    {
        $this->store = $store;
        $this->scanner = $scanner;
        $this->evaluators = $evaluators;
    }

    /**
     * The run the report shows (0 before the first scan finished).
     *
     * @return int
     */
    public function run(): int
    {
        return (int) $this->scanner->state()['current'];
    }

    /**
     * Catalog score, products, items and checks.
     *
     * With how many could be scored, and checks made of checks that apply ("based on X of Y checks").
     *
     * @param int|null $storeId Store view (null: all).
     * @return array score (int|null), products, items, scored, checked, applicable.
     */
    public function summary(?int $storeId): array
    {
        $db = $this->store->connection();
        $totals = $db->select()
            ->from($this->store->table(ItemStore::ITEMS), [
                'products' => new Expression('COUNT(DISTINCT store_id, parent_id)'),
                'items' => new Expression('COUNT(*)'),
                'checked' => new Expression('COALESCE(SUM(checked), 0)'),
                'applicable' => new Expression('COALESCE(SUM(applicable), 0)'),
            ])
            ->where('run_id = ?', $this->run());
        $scores = $db->select()
            ->from($this->store->table(ItemStore::PRODUCTS), [
                'score' => new Expression('AVG(score)'),
                'scored' => new Expression('COUNT(*)'),
            ])
            ->where('run_id = ?', $this->run())
            ->where('score IS NOT NULL');
        if ($storeId !== null) {
            $totals->where('store_id = ?', $storeId);
            $scores->where('store_id = ?', $storeId);
        }
        $total = (array) $db->fetchRow($totals);
        $score = (array) $db->fetchRow($scores);
        return [
            'score' => isset($score['score']) ? (int) round((float) $score['score']) : null,
            'products' => (int) ($total['products'] ?? 0),
            'items' => (int) ($total['items'] ?? 0),
            'scored' => (int) ($score['scored'] ?? 0),
            'checked' => (int) ($total['checked'] ?? 0),
            'applicable' => (int) ($total['applicable'] ?? 0),
        ];
    }

    /**
     * Per rule: products and items that fail or need attention, and items we couldn't check.
     *
     * @param int|null $storeId Store view (null: all).
     * @return array Rule id to products, items, unknown.
     */
    public function issueCounts(?int $storeId): array
    {
        $db = $this->store->connection();
        $select = $db->select()
            ->from($this->store->table(ItemStore::ISSUES), [
                'rule_id',
                'unknown' => new Expression("status = 'unknown'"),
                'products' => new Expression('COUNT(DISTINCT store_id, parent_id)'),
                'items' => new Expression('COUNT(*)'),
            ])
            ->where('run_id = ?', $this->run())
            ->group(['rule_id', new Expression("status = 'unknown'")]);
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        $out = [];
        foreach ($this->evaluators->get()->rules() as $rule) {
            $out[(string) $rule['id']] = ['products' => 0, 'items' => 0, 'unknown' => 0];
        }
        foreach ($db->fetchAll($select) as $row) {
            $id = (string) $row['rule_id'];
            if (!isset($out[$id])) {
                continue;
            }
            if ((int) $row['unknown']) {
                $out[$id]['unknown'] = (int) $row['items'];
            } else {
                $out[$id]['products'] = (int) $row['products'];
                $out[$id]['items'] = (int) $row['items'];
            }
        }
        return $out;
    }

    /**
     * Every item of the current run with its statuses (the CLI report, for test validation).
     *
     * @param int|null $storeId Store view (null: all).
     * @return array
     */
    public function items(?int $storeId): array
    {
        $db = $this->store->connection();
        $select = $db->select()
            ->from(
                $this->store->table(ItemStore::ITEMS),
                ['store_id', 'product_id', 'parent_id', 'sku', 'item', 'score', 'statuses']
            )
            ->where('run_id = ?', $this->run())
            ->order(['store_id ASC', 'item_id ASC']);
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        $out = [];
        foreach ($db->fetchAll($select) as $row) {
            $item = json_decode((string) $row['item'], true);
            $out[] = [
                'store_id' => (int) $row['store_id'],
                'id' => (string) $row['product_id'],
                'parent_id' => (int) $row['parent_id'],
                'sku' => (string) $row['sku'],
                'kind' => is_array($item) ? ($item['kind'] ?? null) : null,
                'item' => is_array($item) ? $item : null,
                'score' => $row['score'] === null ? null : (float) $row['score'],
                'statuses' => json_decode((string) $row['statuses'], true) ?: [],
            ];
        }
        return $out;
    }
}
