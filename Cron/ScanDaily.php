<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Cron;

use Chooza\AiReadyCatalog\Model\Scan\Scanner;

/**
 * Starts a full scan when there is none yet, or the last one finished a day ago.
 */
class ScanDaily
{
    private const EVERY = 86400;

    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @param Scanner $scanner The scan.
     */
    public function __construct(Scanner $scanner)
    {
        $this->scanner = $scanner;
    }

    /**
     * Cron entry point.
     *
     * @return void
     */
    public function execute(): void
    {
        $state = $this->scanner->state();
        if ((int) $state['current'] === 0 || (int) $state['finished_at'] < time() - self::EVERY + 600) {
            $this->scanner->start();
        }
    }
}
