<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Cron;

use Chooza\AiReadyCatalog\Model\Changes as ProductChanges;

/**
 * Handles the product changes recorded since the last run.
 */
class Changes
{
    /**
     * @var ProductChanges
     */
    private $changes;

    /**
     * @param ProductChanges $changes Product changes.
     */
    public function __construct(ProductChanges $changes)
    {
        $this->changes = $changes;
    }

    /**
     * Cron entry point.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->changes->process();
    }
}
