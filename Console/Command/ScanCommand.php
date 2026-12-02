<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Console\Command;

use Chooza\AiReadyCatalog\Model\Changes;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento chooza:arc:scan: runs a full catalog scan now (or queues it, or handles the
 * recorded product changes), then prints the catalog score per store view.
 */
class ScanCommand extends Command
{
    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @var Summary
     */
    private $summary;

    /**
     * @var Changes
     */
    private $changes;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param Scanner $scanner The scan.
     * @param Summary $summary The report.
     * @param Changes $changes Product changes.
     * @param State $appState Application state.
     */
    public function __construct(Scanner $scanner, Summary $summary, Changes $changes, State $appState)
    {
        $this->scanner = $scanner;
        $this->summary = $summary;
        $this->changes = $changes;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('chooza:arc:scan')
            ->setDescription('AI-Ready Catalog: scan the catalog now')
            ->addOption('queue', null, InputOption::VALUE_NONE, 'Queue the scan for the database queue instead')
            ->addOption('changes', null, InputOption::VALUE_NONE, 'Only handle the recorded product changes');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_FRONTEND);
        } catch (\Throwable $error) {
            // The area is already set.
            $output->writeln('', OutputInterface::VERBOSITY_DEBUG);
        }
        if ($input->getOption('changes')) {
            $output->writeln(sprintf('Handled %d changed products.', $this->changes->process()));
            return 0;
        }
        if ($input->getOption('queue')) {
            $output->writeln($this->scanner->start() ? 'Scan queued.' : 'A scan is already running.');
            return 0;
        }
        if (!$this->scanner->start(false) && $this->scanner->state()['status'] !== 'idle') {
            $output->writeln('A scan is already running; finishing it here.');
        }
        $this->scanner->runNow();
        $state = $this->scanner->state();
        if ($state['error'] !== '') {
            $output->writeln('<error>Scan failed: ' . $state['error'] . '</error>');
            return 1;
        }
        $output->writeln(sprintf(
            'Scanned %d products (%d items) in %d s.',
            $state['done'],
            $state['items'],
            $state['seconds']
        ));
        foreach ((array) $state['stores'] as $storeId) {
            $summary = $this->summary->summary((int) $storeId);
            $output->writeln(sprintf(
                'Store view %d: score %s, %d products, based on %d of %d checks.',
                $storeId,
                $summary['score'] ?? '-',
                $summary['products'],
                $summary['checked'],
                $summary['applicable']
            ));
        }
        return 0;
    }
}
