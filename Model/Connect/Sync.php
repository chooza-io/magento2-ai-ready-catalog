<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Connect;

use Chooza\AiReadyCatalog\Model\Product\MapperFactory;
use Chooza\AiReadyCatalog\Model\Product\Source;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\FlagManager;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Sends the catalog to Chooza once connected (the same protocol as the WooCommerce plugin):
 * a full sync, in-stock products first, so the plan's limit keeps the products a shopper
 * can buy; then changes as they happen; a full sync once a day. Only the connected store
 * view is sent (its language); the report covers every store view. Run by cron.
 */
class Sync
{
    public const FULL_FLAG = 'chooza_arc_sync_full';
    public const DIRTY_FLAG = 'chooza_arc_sync_dirty';
    public const STATUS_FLAG = 'chooza_arc_sync_status';
    /** "X of Y accepted" again after Chooza's 15-minute import of changes: 16 minutes. */
    public const STATUS_DELAY = 960;
    public const PER_REQUEST = 100;
    public const PARENT_BATCH = 25;
    public const MAX_ATTEMPTS = 6;
    /** Keys Chooza accepts for a product (the shared product shape), with length caps. */
    public const TEXT_LIMITS = [
        'id' => 150, 'groupId' => 150, 'language' => 20, 'url' => 2000, 'title' => 1000,
        'description' => 100000, 'shortDescription' => 10000, 'currency' => 10, 'availability' => 40,
        'imageUrl' => 2000, 'brand' => 200, 'gtin' => 50, 'mpn' => 100, 'category' => 500,
    ];

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var Source
     */
    private $products;

    /**
     * @var MapperFactory
     */
    private $mapperFactory;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var StockRegistryInterface
     */
    private $stockRegistry;

    /**
     * @param Connection $connection The connection.
     * @param FlagManager $flags Saved state.
     * @param Source $products Products.
     * @param MapperFactory $mapperFactory Product mappers.
     * @param StoreManagerInterface $storeManager Store views.
     * @param StockRegistryInterface $stockRegistry Stock.
     */
    public function __construct(
        Connection $connection,
        FlagManager $flags,
        Source $products,
        MapperFactory $mapperFactory,
        StoreManagerInterface $storeManager,
        StockRegistryInterface $stockRegistry
    ) {
        $this->connection = $connection;
        $this->flags = $flags;
        $this->products = $products;
        $this->mapperFactory = $mapperFactory;
        $this->storeManager = $storeManager;
        $this->stockRegistry = $stockRegistry;
    }

    /**
     * Starts a full sync.
     *
     * @return void
     */
    public function startFull(): void
    {
        $this->flags->saveFlag(self::FULL_FLAG, [
            'phase' => 'start', 'seq' => 0, 'cursor' => 0, 'sent' => 0, 'total' => 0, 'attempts' => 0,
            'retry_at' => 0,
        ]);
    }

    /**
     * Full sync progress (null when none is running).
     *
     * @return array|null
     */
    public function fullState(): ?array
    {
        $state = $this->flags->getFlagData(self::FULL_FLAG);
        return is_array($state) ? $state : null;
    }

    /**
     * Stops all syncing (disconnect, or Chooza no longer accepts the key).
     *
     * @return void
     */
    public function stop(): void
    {
        foreach ([self::FULL_FLAG, self::DIRTY_FLAG, self::STATUS_FLAG] as $flag) {
            $this->flags->deleteFlag($flag);
        }
    }

    /**
     * The cron step.
     *
     * Works on a running full sync for a while, retries changes that couldn't be sent, and asks for
     * "X of Y accepted" when it's due.
     *
     * @param int $seconds Seconds of work.
     * @return void
     */
    public function step(int $seconds): void
    {
        if (!$this->connection->isConnected()) {
            return;
        }
        $state = $this->fullState();
        if ($state !== null && (int) ($state['retry_at'] ?? 0) <= time()) {
            $until = microtime(true) + $seconds;
            do {
                $next = $this->advance();
            } while ($next === 'more' && microtime(true) < $until);
            if ($next === 'retry') {
                $this->retryLater();
            }
            return;
        }
        $dirty = $this->flags->getFlagData(self::DIRTY_FLAG);
        if (is_array($dirty) && $dirty !== []) {
            $this->flags->deleteFlag(self::DIRTY_FLAG);
            $this->sendChanges(array_map('intval', array_keys($dirty)), $dirty);
        }
        $status = $this->flags->getFlagData(self::STATUS_FLAG);
        if (is_array($status) && (int) ($status['due'] ?? 0) <= time()) {
            $this->checkStatus();
        }
    }

    /**
     * Runs the whole full sync in this process (CLI and tests).
     *
     * @return string done or retry.
     */
    public function fullNow(): string
    {
        do {
            $next = $this->advance();
        } while ($next === 'more');
        return $next;
    }

    /**
     * After a temporary failure: wait longer each time; give up after six attempts.
     *
     * @return void
     */
    private function retryLater(): void
    {
        $state = $this->fullState();
        if ($state === null) {
            return;
        }
        ++$state['attempts'];
        if ($state['attempts'] > self::MAX_ATTEMPTS) {
            $connection = $this->connection->state();
            $connection['error'] = 'sync_failed';
            $this->connection->saveState($connection);
            $this->flags->deleteFlag(self::FULL_FLAG);
            return;
        }
        $state['retry_at'] = time() + 60 * (2 ** $state['attempts']);
        $this->flags->saveFlag(self::FULL_FLAG, $state);
    }

    /**
     * One request's worth of the full sync.
     *
     * @return string more, done or retry.
     */
    public function advance(): string
    {
        $state = $this->fullState();
        if ($state === null || !$this->connection->isConnected()) {
            return 'done';
        }
        switch ($state['phase']) {
            case 'start':
                $seq = $this->connection->nextSeq();
                $result = $this->connection->request('POST', '/sync/start', ['seq' => $seq]);
                if (!$result['ok']) {
                    return $this->failed($result);
                }
                $state = array_merge($state, [
                    'phase' => 'instock', 'seq' => $seq, 'cursor' => 0, 'total' => $this->catalogTotal(),
                    'attempts' => 0,
                ]);
                $this->flags->saveFlag(self::FULL_FLAG, $state);
                return 'more';
            case 'instock':
            case 'other':
                return $this->sendBatch($state);
            case 'finish':
                $result = $this->connection->request(
                    'POST',
                    '/sync/finish',
                    ['seq' => (int) $state['seq'], 'total' => (int) $state['total']]
                );
                if (!$result['ok']) {
                    return $this->failed($result);
                }
                $connection = $this->connection->state();
                $connection['last_sync_at'] = time();
                $connection['error'] = '';
                $connection['acceptance'] = $this->acceptanceOf($result['body'], (int) $state['total']);
                $this->connection->saveState($connection);
                $this->flags->deleteFlag(self::FULL_FLAG);
                return 'done';
        }
        return 'done';
    }

    /**
     * Sends the next batch of in-stock products (first pass) or the others (second pass).
     *
     * @param array $state Full sync state.
     * @return string
     */
    private function sendBatch(array $state): string
    {
        $inStock = $state['phase'] === 'instock';
        $store = $this->syncStore();
        $products = $this->products->parents((int) $store->getId(), (int) $state['cursor'], self::PARENT_BATCH);
        if ($products === []) {
            $state['phase'] = $inStock ? 'other' : 'finish';
            $state['cursor'] = 0;
            $this->flags->saveFlag(self::FULL_FLAG, $state);
            return 'more';
        }
        $mapper = $this->mapperFactory->create();
        $items = [];
        foreach ($products as $product) {
            if ($this->isInStock((int) $product->getId(), (int) $store->getWebsiteId()) !== $inStock) {
                continue;
            }
            foreach ($mapper->map($product, $store) as $entry) {
                $items[] = $this->payload($entry['item']);
            }
        }
        foreach (array_chunk($items, self::PER_REQUEST) as $chunk) {
            $result = $this->sendUpserts($chunk);
            if (!$result['ok']) {
                return $this->failed($result);
            }
        }
        $state['cursor'] = (int) end($products)->getId();
        $state['sent'] += count($items);
        $state['attempts'] = 0;
        $this->flags->saveFlag(self::FULL_FLAG, $state);
        return 'more';
    }

    /**
     * Whether a product (or, for a configurable one, the product as a whole) is in stock.
     *
     * @param int $productId Product.
     * @param int $websiteId Website.
     * @return bool
     */
    private function isInStock(int $productId, int $websiteId): bool
    {
        return (bool) $this->stockRegistry->getStockItem($productId, $websiteId)->getIsInStock();
    }

    /**
     * The store view the connection sends.
     *
     * @return \Magento\Store\Api\Data\StoreInterface
     */
    private function syncStore()
    {
        $storeId = (int) $this->connection->state()['store_id'];
        return $storeId > 0 ? $this->storeManager->getStore($storeId) : $this->storeManager->getDefaultStoreView();
    }

    /**
     * The catalog size Chooza shows: parent products of the connected store view.
     *
     * @return int
     */
    public function catalogTotal(): int
    {
        return $this->products->count((int) $this->syncStore()->getId());
    }

    /**
     * "X of Y products accepted" from Chooza's reply (/sync/finish or /sync/status).
     *
     * @param array $body The reply.
     * @param int $total Catalog size sent.
     * @return array
     */
    private function acceptanceOf(array $body, int $total): array
    {
        $skipped = is_array($body['skipped'] ?? null) ? $body['skipped'] : [];
        $reasons = [];
        foreach ((array) ($skipped['reasons'] ?? []) as $reason => $count) {
            if (is_string($reason) && preg_match('/^[a-z_]{1,40}$/', $reason) && (int) $count > 0) {
                $reasons[$reason] = (int) $count;
            }
        }
        arsort($reasons);
        return [
            'accepted' => (int) ($body['accepted'] ?? 0),
            'refused' => (int) ($body['refused'] ?? 0),
            'limit' => (int) ($body['limit'] ?? 0),
            'total' => (int) ($body['total'] ?? $total),
            'over' => (int) ($body['overLimit'] ?? 0),
            'skipped' => [
                'products' => max(0, (int) ($skipped['products'] ?? 0)),
                'in_stock' => max(0, (int) ($skipped['inStock'] ?? 0)),
                'reasons' => $reasons,
            ],
            'updated_at' => time(),
        ];
    }

    /**
     * Asks Chooza for "X of Y accepted" again after its import of changes.
     *
     * While that import hasn't run, or on a temporary failure, it asks again in 5 minutes, up to 6 times.
     *
     * @return string updated, pending or done.
     */
    public function checkStatus(): string
    {
        if (!$this->connection->isConnected() || $this->fullState() !== null) {
            $this->flags->deleteFlag(self::STATUS_FLAG);
            return 'done';
        }
        $total = $this->catalogTotal();
        $result = $this->connection->request('POST', '/sync/status', ['total' => $total]);
        if ($result['ok'] && empty($result['body']['pending'])) {
            $connection = $this->connection->state();
            $connection['acceptance'] = $this->acceptanceOf($result['body'], $total);
            $this->connection->saveState($connection);
            $this->flags->deleteFlag(self::STATUS_FLAG);
            return 'updated';
        }
        $status = $this->flags->getFlagData(self::STATUS_FLAG);
        $attempts = (int) (is_array($status) ? ($status['attempts'] ?? 0) : 0) + 1;
        if (!$this->connection->isConnected() || $attempts > self::MAX_ATTEMPTS) {
            $this->flags->deleteFlag(self::STATUS_FLAG);
            return 'done';
        }
        $this->flags->saveFlag(self::STATUS_FLAG, ['due' => time() + 300, 'attempts' => $attempts]);
        return 'pending';
    }

    /**
     * What to do after a failed request.
     *
     * Key problems stop everything (Connection handled them); a request Chooza refused as wrong isn't
     * retried; other failures are retried later.
     *
     * @param array $result From Connection::request().
     * @return string
     */
    private function failed(array $result): string
    {
        if (!$this->connection->isConnected()) {
            return 'done';
        }
        if (in_array($result['code'], [400, 413], true)) {
            $connection = $this->connection->state();
            $connection['error'] = 'rejected:' . $result['error'];
            $this->connection->saveState($connection);
            $this->flags->deleteFlag(self::FULL_FLAG);
            return 'done';
        }
        return 'retry';
    }

    /**
     * A product as Chooza accepts it: only the shared shape's keys, within its limits.
     *
     * @param array $item Mapped item.
     * @return array
     */
    public function payload(array $item): array
    {
        $out = [];
        foreach (self::TEXT_LIMITS as $key => $max) {
            if (array_key_exists($key, $item)) {
                $out[$key] = $item[$key] === null ? null : mb_substr((string) $item[$key], 0, $max);
            }
        }
        if (isset($item['kind']) && in_array($item['kind'], ['simple', 'variation'], true)) {
            $out['kind'] = $item['kind'];
        }
        foreach (['price', 'length', 'width', 'height', 'weight'] as $key) {
            if (array_key_exists($key, $item)) {
                $out[$key] = $item[$key] === null ? null : mb_substr((string) $item[$key], 0, 40);
            }
        }
        if (array_key_exists('physical', $item)) {
            $out['physical'] = $item['physical'] === null ? null : (bool) $item['physical'];
        }
        if (array_key_exists('additionalImageUrls', $item)) {
            $out['additionalImageUrls'] = is_array($item['additionalImageUrls'])
                ? array_values(array_map(
                    static fn ($url): string => mb_substr((string) $url, 0, 2000),
                    array_slice($item['additionalImageUrls'], 0, 50)
                ))
                : null;
        }
        foreach (['attributes' => 1000, 'variationAttributes' => 200] as $key => $max) {
            if (!array_key_exists($key, $item)) {
                continue;
            }
            if (!is_array($item[$key])) {
                $out[$key] = null;
                continue;
            }
            $values = [];
            foreach ($item[$key] as $name => $value) {
                $values[mb_substr((string) $name, 0, 100)] = $value === null
                    ? null
                    : mb_substr((string) $value, 0, $max);
            }
            // An empty map must stay a JSON object.
            $out[$key] = $values === [] ? new \stdClass() : $values;
        }
        return $out;
    }

    /**
     * Sends products, each with its own sequence number.
     *
     * @param array $items Payloads.
     * @return array From Connection::request().
     */
    private function sendUpserts(array $items): array
    {
        $body = [];
        foreach ($items as $item) {
            $body[] = ['seq' => $this->connection->nextSeq(), 'product' => $item];
        }
        return $this->connection->request('POST', '/products', ['items' => $body]);
    }

    /**
     * Sends changed products: upserts for what exists, deletes for what's gone.
     *
     * On a temporary failure the changes are kept and retried by the next cron step.
     *
     * @param array $parentIds Changed parent products.
     * @param array $known Parent id to the item ids it had before the change.
     * @return void
     */
    public function sendChanges(array $parentIds, array $known): void
    {
        if (!$this->connection->isConnected() || $parentIds === []) {
            return;
        }
        $store = $this->syncStore();
        $mapper = $this->mapperFactory->create();
        $items = [];
        foreach ($this->products->parents((int) $store->getId(), 0, count($parentIds), $parentIds) as $product) {
            foreach ($mapper->map($product, $store) as $entry) {
                $items[] = $this->payload($entry['item']);
            }
        }
        $present = [];
        foreach ($items as $item) {
            $present[(string) $item['id']] = true;
        }
        $deletes = [];
        foreach ($parentIds as $parentId) {
            $ids = (array) ($known[$parentId] ?? []);
            $ids[] = (string) $parentId;
            foreach ($ids as $id) {
                if (!isset($present[(string) $id])) {
                    $deletes[(string) $id] = true;
                }
            }
        }
        $ok = true;
        foreach (array_chunk($items, self::PER_REQUEST) as $chunk) {
            $ok = $ok && $this->sendUpserts($chunk)['ok'];
        }
        foreach (array_chunk(array_keys($deletes), self::PER_REQUEST) as $chunk) {
            $body = [];
            foreach ($chunk as $id) {
                $body[] = ['seq' => $this->connection->nextSeq(), 'id' => (string) $id];
            }
            $ok = $ok && $this->connection->request('POST', '/products/delete', ['items' => $body])['ok'];
        }
        if ($ok) {
            $this->flags->saveFlag(self::STATUS_FLAG, ['due' => time() + self::STATUS_DELAY, 'attempts' => 0]);
        } elseif ($this->connection->isConnected()) {
            $dirty = $this->flags->getFlagData(self::DIRTY_FLAG);
            $dirty = is_array($dirty) ? $dirty : [];
            foreach ($parentIds as $parentId) {
                $dirty[$parentId] = $known[$parentId] ?? [];
            }
            $this->flags->saveFlag(self::DIRTY_FLAG, $dirty);
        }
    }
}
