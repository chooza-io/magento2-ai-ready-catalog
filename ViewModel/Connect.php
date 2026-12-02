<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\ViewModel;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The Connect page: the connection's state (never its keys) and the store views to choose from.
 */
class Connect implements ArgumentInterface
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
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Connection $connection The connection.
     * @param Sync $sync The sync.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(Connection $connection, Sync $sync, StoreManagerInterface $storeManager)
    {
        $this->connection = $connection;
        $this->sync = $sync;
        $this->storeManager = $storeManager;
    }

    /**
     * Connection state.
     *
     * @return array
     */
    public function state(): array
    {
        return $this->connection->state();
    }

    /**
     * Full sync progress, or null.
     *
     * @return array|null
     */
    public function fullSync(): ?array
    {
        return $this->sync->fullState();
    }

    /**
     * Active store views: id to "Website › Store view".
     *
     * @return array
     */
    public function storeViews(): array
    {
        $out = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ($store->getIsActive()) {
                $out[(int) $store->getId()] = $store->getWebsite()->getName() . ' › ' . $store->getName();
            }
        }
        return $out;
    }

    /**
     * The default store view's id.
     *
     * @return int
     */
    public function defaultStoreId(): int
    {
        return (int) $this->storeManager->getDefaultStoreView()->getId();
    }
}
