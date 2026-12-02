<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\ViewModel;

use Chooza\AiReadyCatalog\Model\Quality\EvaluatorProvider;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The report page's summary: per store view, the catalog score and the issues to fix first.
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
     * @param Summary $summary The report.
     * @param Scanner $scanner The scan.
     * @param EvaluatorProvider $evaluators The shared rules.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(
        Summary $summary,
        Scanner $scanner,
        EvaluatorProvider $evaluators,
        StoreManagerInterface $storeManager
    ) {
        $this->summary = $summary;
        $this->scanner = $scanner;
        $this->evaluators = $evaluators;
        $this->storeManager = $storeManager;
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
     * Per store view of the current scan: its name, summary and issues, worst first.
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
                        'level' => (string) ($rules[$id]['level'] ?? ''),
                        'products' => $counts['products'],
                        'weight' => (int) ($rules[$id]['weight'] ?? 0),
                    ];
                }
            }
            usort($issues, static function (array $a, array $b): int {
                return [$b['weight'] * $b['products'], $a['id']] <=> [$a['weight'] * $a['products'], $b['id']];
            });
            $out[] = [
                'id' => $storeId,
                'name' => $store->getWebsite()->getName() . ' › ' . $store->getName(),
                'summary' => $this->summary->summary($storeId),
                'issues' => $issues,
            ];
        }
        return $out;
    }
}
