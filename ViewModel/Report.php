<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\ViewModel;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Chooza\AiReadyCatalog\Model\Quality\EvaluatorProvider;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The report page's summary: per store view, the catalog score, how many products the OpenAI
 * feed takes (from the feed build's own validation), and the issues to fix first.
 */
class Report implements ArgumentInterface
{
    /**
     * @var Summary
     */
    private $summary;

    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @var EvaluatorProvider
     */
    private $evaluators;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var Builder
     */
    private $feed;

    /**
     * @param Summary $summary The report.
     * @param Scanner $scanner The scan.
     * @param EvaluatorProvider $evaluators The shared rules.
     * @param StoreManagerInterface $storeManager Store views.
     * @param Builder $feed The OpenAI feed (its saved status).
     */
    public function __construct(
        Summary $summary,
        Scanner $scanner,
        EvaluatorProvider $evaluators,
        StoreManagerInterface $storeManager,
        Builder $feed
    ) {
        $this->summary = $summary;
        $this->scanner = $scanner;
        $this->evaluators = $evaluators;
        $this->storeManager = $storeManager;
        $this->feed = $feed;
    }

    /**
     * The scan state.
     *
     * @return array
     */
    public function scan(): array
    {
        return $this->scanner->state();
    }

    /**
     * Per store view of the current scan: its name, summary, feed readiness and issues.
     *
     * Issues are in "fix first" order: the rules the OpenAI feed requires, then the helpful
     * ones, each group by products affected.
     *
     * @return array
     */
    public function stores(): array
    {
        $rules = [];
        foreach ($this->evaluators->get()->rules() as $rule) {
            $rules[(string) $rule['id']] = $rule;
        }
        $out = [];
        foreach ((array) $this->scanner->state()['stores'] as $storeId) {
            $storeId = (int) $storeId;
            try {
                $store = $this->storeManager->getStore($storeId);
            } catch (\Throwable $error) {
                continue;
            }
            $issues = [];
            foreach ($this->summary->issueCounts($storeId) as $id => $counts) {
                if ($counts['products'] > 0 && isset($rules[$id])) {
                    $issues[] = [
                        'id' => $id,
                        'issue' => (string) ($rules[$id]['issue'] ?? $rules[$id]['label']),
                        'why' => (string) ($rules[$id]['why'] ?? ''),
                        'required' => ($rules[$id]['basis'] ?? '') === 'spec',
                        'products' => $counts['products'],
                    ];
                }
            }
            usort($issues, static function (array $a, array $b): int {
                return [$b['required'], $b['products'], $a['id']] <=> [$a['required'], $a['products'], $b['id']];
            });
            $out[] = [
                'id' => $storeId,
                'name' => $store->getWebsite()->getName() . ' › ' . $store->getName(),
                'summary' => $this->summary->summary($storeId),
                'feed' => $this->feedReady($storeId),
                'issues' => $issues,
            ];
        }
        return $out;
    }

    /**
     * How many products the store view's last feed build took.
     *
     * A product is feed-ready when at least one of its rows (itself or a variation) is in the
     * feed. Null before a feed build that counted products.
     *
     * @param int $storeId Store view.
     * @return array|null ready, products, reason (the most common reason rows are left out, in
     *                    words; '' when none).
     */
    public function feedReady(int $storeId): ?array
    {
        $status = $this->feed->status($storeId);
        if (!isset($status['products'], $status['products_ready'])) {
            return null;
        }
        $reasons = (array) ($status['reasons'] ?? []);
        arsort($reasons);
        $main = (string) array_key_first($reasons);
        return [
            'ready' => (int) $status['products_ready'],
            'products' => (int) $status['products'],
            'reason' => $main === '' ? '' : (string) (Feed::REASONS[$main] ?? $main),
        ];
    }
}
