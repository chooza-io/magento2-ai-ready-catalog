<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Cron;

use Chooza\AiReadyCatalog\Model\Connect\Sync as ChoozaSync;

/**
 * One sync step a minute (nothing happens unless the store is connected).
 */
class Sync
{
    private const SECONDS = 40;

    /**
     * @var ChoozaSync
     */
    private $sync;

    /**
     * @param ChoozaSync $sync The sync.
     */
    public function __construct(ChoozaSync $sync)
    {
        $this->sync = $sync;
    }

    /**
     * Cron entry point.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->sync->step(self::SECONDS);
    }
}
