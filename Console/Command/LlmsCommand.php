<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Console\Command;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento chooza:arc:llms: for one store view, whether llms.txt is on, what would stop it
 * (with --check, after reading /llms.txt over HTTP first), and its text.
 */
class LlmsCommand extends Command
{
    /**
     * @var Service
     */
    private $llms;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param Service $llms llms.txt.
     * @param StoreManagerInterface $storeManager Store views.
     * @param State $appState Application state.
     */
    public function __construct(Service $llms, StoreManagerInterface $storeManager, State $appState)
    {
        $this->llms = $llms;
        $this->storeManager = $storeManager;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('chooza:arc:llms')
            ->setDescription('AI-Ready Catalog: llms.txt status, conflicts and text for a store view')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code', 'default')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Read /llms.txt over HTTP first (the live check)');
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
        $store = $this->storeManager->getStore((string) $input->getOption('store'));
        $this->storeManager->setCurrentStore($store);
        $check = $input->getOption('check')
            ? $this->llms->checkNow($store)
            : $this->llms->lastCheck((int) $store->getId());
        $output->writeln((string) json_encode([
            'store' => $store->getCode(),
            'enabled' => $this->llms->isEnabled((int) $store->getId()),
            'conflicts' => $this->llms->conflicts($store),
            'check' => $check,
            'text' => $this->llms->text($store),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
