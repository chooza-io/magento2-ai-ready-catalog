<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Chooza\AiReadyCatalog\Model\Scan\ItemStore;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\FlagManager;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Product changes (save, delete, stock): recorded when they happen, handled by cron a few
 * minutes later, many changes at once. They are sent to Chooza when connected, rescanned for
 * the report, and the feeds are marked for rebuilding.
 */
class Changes
{
    public const CHANGED_FLAG = 'chooza_arc_changed';
    public const FEED_DIRTY_FLAG = 'chooza_arc_feed_dirty';
    /** Products handled per cron run; the rest wait for the next one. */
    private const PER_RUN = 500;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var Configurable
     */
    private $configurable;

    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @var ItemStore
     */
    private $items;

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var Sync
     */
    private $sync;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param FlagManager $flags Saved state.
     * @param Configurable $configurable Configurable products.
     * @param Scanner $scanner The scan.
     * @param ItemStore $items The scan's tables.
     * @param Connection $connection The Chooza connection.
     * @param Sync $sync The sync.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(
        FlagManager $flags,
        Configurable $configurable,
        Scanner $scanner,
        ItemStore $items,
        Connection $connection,
        Sync $sync,
        StoreManagerInterface $storeManager
    ) {
        $this->flags = $flags;
        $this->configurable = $configurable;
        $this->scanner = $scanner;
        $this->items = $items;
        $this->connection = $connection;
        $this->sync = $sync;
        $this->storeManager = $storeManager;
    }

    /**
     * Records changed products (a child counts as a change of its configurable parents).
     *
     * @param array $productIds Product ids.
     * @return void
     */
    public function record(array $productIds): void
    {
        $ids = array_map('intval', $productIds);
        foreach ($ids as $id) {
            foreach ($this->configurable->getParentIdsByChild($id) as $parentId) {
                $ids[] = (int) $parentId;
            }
        }
        $changed = $this->flags->getFlagData(self::CHANGED_FLAG);
        $changed = is_array($changed) ? $changed : [];
        foreach (array_filter($ids) as $id) {
            $changed[(string) $id] = time();
        }
        $this->flags->saveFlag(self::CHANGED_FLAG, $changed);
    }

    /**
     * Handles the changes recorded so far.
     *
     * @return int How many products were handled.
     */
    public function process(): int
    {
        $changed = $this->flags->getFlagData(self::CHANGED_FLAG);
        if (!is_array($changed) || $changed === []) {
            return 0;
        }
        $now = array_slice(array_keys($changed), 0, self::PER_RUN);
        $rest = array_slice($changed, self::PER_RUN, null, true);
        if ($rest === []) {
            $this->flags->deleteFlag(self::CHANGED_FLAG);
        } else {
            $this->flags->saveFlag(self::CHANGED_FLAG, $rest);
        }
        $ids = array_map('intval', $now);
        if ($this->connection->isConnected()) {
            $this->sync->sendChanges($ids, $this->knownItems($ids));
        }
        $this->scanner->rescan($ids);
        $this->flags->saveFlag(self::FEED_DIRTY_FLAG, time());
        return count($ids);
    }

    /**
     * The item ids the report has for these products in the connected store view.
     *
     * What there was before the change, so removed variations are deleted on Chooza too.
     *
     * @param array $parentIds Parent products.
     * @return array Parent id to item ids.
     */
    private function knownItems(array $parentIds): array
    {
        $storeId = (int) $this->connection->state()['store_id'];
        if ($storeId === 0) {
            $storeId = (int) $this->storeManager->getDefaultStoreView()->getId();
        }
        $out = [];
        foreach ($this->items->itemsOf((int) $this->scanner->state()['current'], $parentIds) as $row) {
            if ((int) $row['store_id'] === $storeId) {
                $out[(int) $row['parent_id']][] = (string) $row['product_id'];
            }
        }
        return $out;
    }
}
