<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Observer;

use Chooza\AiReadyCatalog\Model\Changes;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Records a product save, delete or stock change; cron handles it a few minutes later.
 * Nothing is sent or rescanned during the admin's request.
 */
class ProductChanged implements ObserverInterface
{
    /**
     * @var Changes
     */
    private $changes;

    /**
     * @param Changes $changes Product changes.
     */
    public function __construct(Changes $changes)
    {
        $this->changes = $changes;
    }

    /**
     * Records the product of a product save, delete or stock event.
     *
     * The events: catalog_product_save_after, catalog_product_delete_after and
     * cataloginventory_stock_item_save_after.
     *
     * @param Observer $observer Event.
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $product = $event->getData('product');
        $item = $event->getData('item');
        $id = 0;
        if (is_object($product) && method_exists($product, 'getId')) {
            $id = (int) $product->getId();
        } elseif (is_object($item) && method_exists($item, 'getProductId')) {
            $id = (int) $item->getProductId();
        }
        if ($id > 0) {
            $this->changes->record([$id]);
        }
    }
}
