<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Observer;

use Chooza\AiReadyCatalog\Model\Config;
use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * The module's settings were saved: if the feed address setting changed, each store view's
 * public copy is put in place or removed now (turning it off takes effect at once).
 */
class FeedSettingsSaved implements ObserverInterface
{
    /**
     * @var Builder
     */
    private $builder;

    /**
     * @param Builder $builder Feeds.
     */
    public function __construct(Builder $builder)
    {
        $this->builder = $builder;
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        $changed = (array) $observer->getEvent()->getData('changed_paths');
        if ($changed === [] || in_array(Config::FEED_PUBLIC, $changed, true)) {
            $this->builder->publishAll();
        }
    }
}
