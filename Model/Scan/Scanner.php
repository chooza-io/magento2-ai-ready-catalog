<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Scan;

use Chooza\AiReadyCatalog\Model\Product\Mapper;
use Chooza\AiReadyCatalog\Model\Product\MapperFactory;
use Chooza\AiReadyCatalog\Model\Quality\EvaluatorProvider;
use Chooza\AiReadyCatalog\Model\Product\Source;
use Magento\Framework\FlagManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The catalog scan, in steps, so it never runs on a storefront request and never needs the
 * whole catalog in memory (the same three phases as the WooCommerce plugin):
 *
 * 1. mapping: per store view, parent products in batches of 100; each item's data and its
 *    context facts (what it adds to the category-peer and variant checks) are saved;
 * 2. context: per store view, the context is built from the saved facts, streamed;
 * 3. scoring: items in batches; statuses, scores and issues are saved, then the report rows.
 *
 * A finished run replaces the previous one, so the report always shows a whole scan. Each
 * step is a message on the database queue (chooza_arc.scan.step) that queues the next one.
 * Changed products are rescanned against the latest context; the daily scan refreshes it.
 */
class Scanner
{
    public const STATE_FLAG = 'chooza_arc_scan';
    public const CONTEXT_FLAG = 'chooza_arc_context';
    public const TOPIC = 'chooza_arc.scan.step';
    /** Parent products per mapping batch. */
    public const BATCH = 100;
    /** Items per scoring batch. */
    public const SCORE_BATCH = 250;
    /** Seconds of work per queue message. */
    public const STEP_SECONDS = 20;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var ItemStore
     */
    private $store;

    /**
     * @var EvaluatorProvider
     */
    private $evaluators;

    /**
     * @var MapperFactory
     */
    private $mapperFactory;

    /**
     * @var Source
     */
    private $products;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var PublisherInterface
     */
    private $publisher;

    /**
     * @param FlagManager $flags Saved state.
     * @param ItemStore $store The scan's tables.
     * @param EvaluatorProvider $evaluators The shared rules.
     * @param MapperFactory $mapperFactory Product mappers.
     * @param Source $products The products to scan.
     * @param StoreManagerInterface $storeManager Store views.
     * @param PublisherInterface $publisher The message queue.
     */
    public function __construct(
        FlagManager $flags,
        ItemStore $store,
        EvaluatorProvider $evaluators,
        MapperFactory $mapperFactory,
        Source $products,
        StoreManagerInterface $storeManager,
        PublisherInterface $publisher
    ) {
        $this->flags = $flags;
        $this->store = $store;
        $this->evaluators = $evaluators;
        $this->mapperFactory = $mapperFactory;
        $this->products = $products;
        $this->storeManager = $storeManager;
        $this->publisher = $publisher;
    }

    /**
     * Scan state, with defaults. "current" is the finished run the report shows.
     *
     * @return array
     */
    public function state(): array
    {
        $state = $this->flags->getFlagData(self::STATE_FLAG);
        return array_merge([
            'status' => 'idle',
            'run' => 0,
            'current' => 0,
            'stores' => [],
            'store_index' => 0,
            'cursor' => 0,
            'done' => 0,
            'items' => 0,
            'scored' => 0,
            'sources' => [],
            'started_at' => 0,
            'finished_at' => 0,
            'seconds' => 0,
            'error' => '',
        ], is_array($state) ? $state : []);
    }

    /**
     * Saves the scan state.
     *
     * @param array $state State.
     * @return void
     */
    private function saveState(array $state): void
    {
        $this->flags->saveFlag(self::STATE_FLAG, $state);
    }

    /**
     * Whether a scan is running.
     *
     * @return bool
     */
    public function isRunning(): bool
    {
        return $this->state()['status'] !== 'idle';
    }

    /**
     * Starts a full scan of every active store view (nothing happens if one is running).
     *
     * @param bool $queue Queue the first step (false: the caller runs it, e.g. the CLI).
     * @return bool Whether a scan was started.
     */
    public function start(bool $queue = true): bool
    {
        $state = $this->state();
        if ($state['status'] !== 'idle') {
            return false;
        }
        $stores = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ($store->getIsActive()) {
                $stores[] = (int) $store->getId();
            }
        }
        sort($stores);
        $run = max((int) $state['run'], (int) $state['current']) + 1;
        $this->store->keepOnly((int) $state['current']);
        $this->saveState(array_merge($state, [
            'status' => 'mapping',
            'run' => $run,
            'stores' => $stores,
            'store_index' => 0,
            'cursor' => 0,
            'done' => 0,
            'items' => 0,
            'scored' => 0,
            'sources' => [],
            'started_at' => time(),
            'error' => '',
        ]));
        if ($queue) {
            $this->queue();
        }
        return true;
    }

    /**
     * Queues the next step.
     *
     * @return void
     */
    public function queue(): void
    {
        $this->publisher->publish(self::TOPIC, (string) $this->state()['run']);
    }

    /**
     * Works for a while, then says whether there is more to do.
     *
     * @param int $seconds Seconds of work.
     * @return bool
     */
    public function work(int $seconds): bool
    {
        $until = microtime(true) + $seconds;
        do {
            $more = $this->advance();
        } while ($more && microtime(true) < $until);
        return $more;
    }

    /**
     * Runs the whole scan in this process (CLI and tests).
     *
     * @return void
     */
    public function runNow(): void
    {
        while ($this->advance()) {
            // One batch at a time until the run is finished.
            continue;
        }
    }

    /**
     * Does one batch of the current phase.
     *
     * @return bool Whether there is more to do.
     */
    public function advance(): bool
    {
        $state = $this->state();
        try {
            switch ($state['status']) {
                case 'mapping':
                    return $this->mapBatch($state);
                case 'context':
                    return $this->buildContexts($state);
                case 'scoring':
                    return $this->scoreBatch($state);
                default:
                    return false;
            }
        } catch (\Throwable $error) {
            $state['status'] = 'idle';
            $state['error'] = mb_substr($error->getMessage(), 0, 300);
            $this->saveState($state);
            return false;
        }
    }

    /**
     * Maps the next batch of parent products of the current store view.
     *
     * @param array $state State.
     * @return bool
     */
    private function mapBatch(array $state): bool
    {
        $storeIds = (array) $state['stores'];
        $index = (int) $state['store_index'];
        if (!isset($storeIds[$index])) {
            $state['status'] = 'context';
            $this->saveState($state);
            return true;
        }
        $storeId = (int) $storeIds[$index];
        $products = $this->products->parents($storeId, (int) $state['cursor'], self::BATCH);
        if ($products === []) {
            $state['store_index'] = $index + 1;
            $state['cursor'] = 0;
            $this->saveState($state);
            return true;
        }
        $mapper = $this->mapperFactory->create();
        $items = $this->mapProducts($mapper, (int) $state['run'], $storeId, $products);
        $state['cursor'] = (int) end($products)->getId();
        $state['done'] += count($products);
        $state['items'] += $items;
        $state['sources'] = $this->mergeSources((array) $state['sources'], $mapper->sources());
        $this->saveState($state);
        return true;
    }

    /**
     * Maps products and saves their items; returns how many items.
     *
     * @param Mapper $mapper Mapper.
     * @param int $run Run.
     * @param int $storeId Store view.
     * @param array $products Products loaded for the store view.
     * @return int
     */
    private function mapProducts(Mapper $mapper, int $run, int $storeId, array $products): int
    {
        $evaluator = $this->evaluators->get();
        $store = $this->storeManager->getStore($storeId);
        $count = 0;
        foreach ($products as $product) {
            $entries = [];
            foreach ($mapper->map($product, $store) as $entry) {
                $entries[] = [
                    'item' => $entry['item'],
                    'sku' => $entry['extra']['sku'],
                    'facts' => $evaluator->context_facts($entry['item']),
                ];
            }
            $this->store->addProduct(
                $run,
                $storeId,
                (int) $product->getId(),
                (string) $product->getSku(),
                $mapper->plain($product->getName()),
                $entries
            );
            $count += count($entries);
        }
        return $count;
    }

    /**
     * Builds and saves each store view's context from the saved facts.
     *
     * @param array $state State.
     * @return bool
     */
    private function buildContexts(array $state): bool
    {
        $run = (int) $state['run'];
        $contexts = [];
        foreach ((array) $state['stores'] as $storeId) {
            $contexts[(string) $storeId] = $this->evaluators->get()->context_from_facts(
                $this->store->facts($run, (int) $storeId)
            );
        }
        $this->flags->saveFlag(self::CONTEXT_FLAG, ['run' => $run, 'contexts' => $contexts]);
        $state['status'] = 'scoring';
        $state['cursor'] = 0;
        $this->saveState($state);
        return true;
    }

    /**
     * Scores the next batch of items; the last batch finishes the run.
     *
     * @param array $state State.
     * @return bool
     */
    private function scoreBatch(array $state): bool
    {
        $run = (int) $state['run'];
        $rows = $this->store->itemsAfter($run, (int) $state['cursor'], self::SCORE_BATCH);
        if ($rows === []) {
            $this->finishRun($state);
            return false;
        }
        $this->scoreRows($run, $rows, $this->contexts($run));
        $state['cursor'] = (int) end($rows)['item_id'];
        $state['scored'] += count($rows);
        $this->saveState($state);
        return true;
    }

    /**
     * Evaluates item rows and saves their results.
     *
     * @param int $run Run.
     * @param array $rows Item rows.
     * @param array $contexts Store view id to context.
     * @return void
     */
    private function scoreRows(int $run, array $rows, array $contexts): void
    {
        $empty = ['peers' => [], 'variants' => []];
        $evaluator = $this->evaluators->get();
        foreach ($rows as $row) {
            $item = json_decode((string) $row['item'], true);
            if (!is_array($item)) {
                continue;
            }
            $result = $evaluator->evaluate_product($item, $contexts[(string) $row['store_id']] ?? $empty);
            $this->store->saveResult($run, $row, $result);
        }
    }

    /**
     * Makes the finished run the current one and drops the previous run.
     *
     * @param array $state State.
     * @return void
     */
    private function finishRun(array $state): void
    {
        $run = (int) $state['run'];
        $this->store->summarise($run);
        $this->store->keepOnly($run);
        $state['status'] = 'idle';
        $state['current'] = $run;
        $state['finished_at'] = time();
        $state['seconds'] = time() - (int) $state['started_at'];
        $this->saveState($state);
    }

    /**
     * The contexts saved for a run (empty when none).
     *
     * @param int $run Run.
     * @return array
     */
    private function contexts(int $run): array
    {
        $saved = $this->flags->getFlagData(self::CONTEXT_FLAG);
        return is_array($saved) && (int) ($saved['run'] ?? 0) === $run ? (array) ($saved['contexts'] ?? []) : [];
    }

    /**
     * Rescans changed parent products in every store view against the current context.
     *
     * Products no longer enabled or visible drop out of the report.
     *
     * @param array $parentIds Parent product ids.
     * @return void
     */
    public function rescan(array $parentIds): void
    {
        $state = $this->state();
        $run = (int) $state['current'];
        $parentIds = array_values(array_unique(array_map('intval', $parentIds)));
        if ($run === 0 || $state['status'] !== 'idle' || $parentIds === []) {
            return;
        }
        $this->store->removeProducts($run, $parentIds);
        $mapper = $this->mapperFactory->create();
        foreach ((array) $state['stores'] as $storeId) {
            $products = $this->products->parents((int) $storeId, 0, count($parentIds), $parentIds);
            $this->mapProducts($mapper, $run, (int) $storeId, $products);
        }
        $this->scoreRows($run, $this->store->itemsOf($run, $parentIds), $this->contexts($run));
        $this->store->summarise($run, $parentIds);
    }

    /**
     * Adds a batch's source counts to the run's.
     *
     * @param array $total Run counts.
     * @param array $batch Batch counts.
     * @return array
     */
    private function mergeSources(array $total, array $batch): array
    {
        foreach ($batch as $field => $labels) {
            foreach ($labels as $label => $count) {
                $total[$field][$label] = ($total[$field][$label] ?? 0) + $count;
            }
        }
        return $total;
    }
}
