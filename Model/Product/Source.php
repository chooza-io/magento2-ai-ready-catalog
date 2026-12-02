<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Product;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;

/**
 * The products the report, the feed and the sync work on: enabled, in the store view's
 * website, and shown in the catalog or search (a child that is only part of a configurable
 * product is read through its parent).
 */
class Source
{
    /**
     * @var CollectionFactory
     */
    private $collectionFactory;

    /**
     * @param CollectionFactory $collectionFactory Products.
     */
    public function __construct(CollectionFactory $collectionFactory)
    {
        $this->collectionFactory = $collectionFactory;
    }

    /**
     * Parent products after an id, loaded for a store view, in id order.
     *
     * @param int $storeId Store view.
     * @param int $after Cursor (0 to start).
     * @param int $limit Batch size.
     * @param array|null $ids Only these products.
     * @return array
     */
    public function parents(int $storeId, int $after, int $limit, ?array $ids = null): array
    {
        $collection = $this->base($storeId)
            ->addAttributeToSelect('*')
            ->addAttributeToFilter('entity_id', ['gt' => $after])
            ->addUrlRewrite()
            ->setOrder('entity_id', 'ASC')
            ->setPageSize($limit)
            ->setCurPage(1);
        if ($ids !== null) {
            $collection->addAttributeToFilter('entity_id', ['in' => array_map('intval', $ids)]);
        }
        $collection->addMediaGalleryData();
        return array_values($collection->getItems());
    }

    /**
     * How many parent products a store view has (the catalog size).
     *
     * @param int $storeId Store view.
     * @return int
     */
    public function count(int $storeId): int
    {
        return (int) $this->base($storeId)->getSize();
    }

    /**
     * The filtered collection.
     *
     * @param int $storeId Store view.
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    private function base(int $storeId)
    {
        $collection = $this->collectionFactory->create();
        // Out-of-stock products are part of the catalog (the report rates them; the feed says
        // out_of_stock). Without this flag Magento's frontend stock filter drops them when the
        // store hides out-of-stock products, which is the default.
        $collection->setFlag('has_stock_status_filter', true);
        return $collection
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
    }
}
