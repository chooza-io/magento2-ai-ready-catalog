<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Cron;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;

/**
 * A full sync once a day, so anything a change didn't reach is brought up to date.
 */
class SyncDaily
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
     * @param Connection $connection The connection.
     * @param Sync $sync The sync.
     */
    public function __construct(Connection $connection, Sync $sync)
    {
        $this->connection = $connection;
        $this->sync = $sync;
    }

    /**
     * Cron entry point.
     *
     * @return void
     */
    public function execute(): void
    {
        if ($this->connection->isConnected() && $this->sync->fullState() === null) {
            $this->sync->startFull();
        }
    }
}
