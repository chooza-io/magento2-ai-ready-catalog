<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Cron;

use Chooza\AiReadyCatalog\Model\Changes;
use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Framework\FlagManager;

/**
 * Rebuilds the feeds once a day, and after product changes or "Rebuild now" (checked every 10 minutes).
 */
class Feed
{
    private const LAST_FLAG = 'chooza_arc_feed_last';
    private const EVERY = 86400;

    /**
     * @var Builder
     */
    private $builder;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @param Builder $builder The feed.
     * @param FlagManager $flags Saved state.
     */
    public function __construct(Builder $builder, FlagManager $flags)
    {
        $this->builder = $builder;
        $this->flags = $flags;
    }

    /**
     * Cron entry point.
     *
     * @return void
     */
    public function execute(): void
    {
        $last = (int) $this->flags->getFlagData(self::LAST_FLAG);
        $dirty = (int) $this->flags->getFlagData(Changes::FEED_DIRTY_FLAG);
        if ($last > time() - self::EVERY && $dirty <= $last) {
            return;
        }
        $started = time();
        $this->builder->buildAll();
        $this->flags->saveFlag(self::LAST_FLAG, $started);
    }
}
