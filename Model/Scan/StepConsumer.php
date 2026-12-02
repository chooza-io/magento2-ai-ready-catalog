<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Scan;

/**
 * The database-queue handler: one scan step, then the next step is queued.
 */
class StepConsumer
{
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
     * Works on the scan for a while; queues another step if it isn't finished.
     *
     * @param string $run The run the message was queued for.
     * @return void
     */
    public function process(string $run): void
    {
        // A message from an older run (e.g. queued twice) does nothing.
        if ((int) $run !== (int) $this->scanner->state()['run']) {
            return;
        }
        if ($this->scanner->work(Scanner::STEP_SECONDS)) {
            $this->scanner->queue();
        }
    }
}
