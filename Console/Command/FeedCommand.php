<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Console\Command;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento chooza:arc:feed: rebuilds the OpenAI feed now and prints each store view's
 * status as JSON (rows written, rows left out by reason, file).
 */
class FeedCommand extends Command
{
    /**
     * @var Builder
     */
    private $builder;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param Builder $builder The feed.
     * @param StoreManagerInterface $storeManager Store views.
     * @param State $appState Application state.
     */
    public function __construct(Builder $builder, StoreManagerInterface $storeManager, State $appState)
    {
        $this->builder = $builder;
        $this->storeManager = $storeManager;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('chooza:arc:feed')
            ->setDescription('AI-Ready Catalog: rebuild the OpenAI feed now')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code (default: every store view)');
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
        $code = $input->getOption('store');
        $result = $code !== null
            ? [(string) $code => $this->builder->build($this->storeManager->getStore((string) $code))]
            : $this->builder->buildAll();
        $output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return 0;
    }
}
