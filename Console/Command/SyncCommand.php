<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Console\Command;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento chooza:arc:sync: runs a full sync with Chooza now (only when connected), then
 * prints the connection state as JSON (never the keys).
 */
class SyncCommand extends Command
{
    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var Sync
     */
    private $sync;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param Connection $connection The connection.
     * @param Sync $sync The sync.
     * @param State $appState Application state.
     */
    public function __construct(Connection $connection, Sync $sync, State $appState)
    {
        $this->connection = $connection;
        $this->sync = $sync;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('chooza:arc:sync')
            ->setDescription('AI-Ready Catalog: full sync with Chooza now (when connected)');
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
        if (!$this->connection->isConnected()) {
            $output->writeln('<error>Not connected to Chooza.</error>');
            return 1;
        }
        if ($this->sync->fullState() === null) {
            $this->sync->startFull();
        }
        $result = $this->sync->fullNow();
        $output->writeln((string) json_encode(
            ['result' => $result, 'connection' => $this->connection->state()],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ));
        return $result === 'done' ? 0 : 1;
    }
}
