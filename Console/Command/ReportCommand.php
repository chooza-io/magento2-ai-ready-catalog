<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Console\Command;

use Chooza\AiReadyCatalog\Model\Report\Summary;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento chooza:arc:report: the current scan as JSON (scan state, summary and issue
 * counts per store view, and with --items every item's statuses), for checks and tests.
 */
class ReportCommand extends Command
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
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Summary $summary The report.
     * @param Scanner $scanner The scan.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(Summary $summary, Scanner $scanner, StoreManagerInterface $storeManager)
    {
        $this->summary = $summary;
        $this->scanner = $scanner;
        $this->storeManager = $storeManager;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('chooza:arc:report')
            ->setDescription('AI-Ready Catalog: the current report as JSON')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view id (default: every store view)')
            ->addOption('items', null, InputOption::VALUE_NONE, 'Include every item with its statuses');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $this->scanner->state();
        $storeIds = $input->getOption('store') !== null
            ? [(int) $input->getOption('store')]
            : array_map('intval', (array) $state['stores']);
        $codes = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            $codes[(string) $store->getId()] = (string) $store->getCode();
        }
        $report = ['scan' => $state, 'codes' => $codes, 'stores' => []];
        foreach ($storeIds as $storeId) {
            $report['stores'][(string) $storeId] = [
                'summary' => $this->summary->summary($storeId),
                'issues' => $this->summary->issueCounts($storeId),
            ];
            if ($input->getOption('items')) {
                $report['stores'][(string) $storeId]['items'] = $this->summary->items($storeId);
            }
        }
        $output->writeln((string) json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
        return 0;
    }
}
