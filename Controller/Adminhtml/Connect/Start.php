<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Connect;

use Chooza\AiReadyCatalog\Model\Config;
use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "Connect to Chooza": a fresh key pair, then off to chooza.io with the store's address, a
 * callback, a random state and the public key. Nothing is sent before this click.
 */
class Start extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::connect';

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Context $context Context.
     * @param Connection $connection The connection.
     * @param Config $config The module's settings.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(
        Context $context,
        Connection $connection,
        Config $config,
        StoreManagerInterface $storeManager
    ) {
        parent::__construct($context);
        $this->connection = $connection;
        $this->config = $config;
        $this->storeManager = $storeManager;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $storeId = (int) $this->getRequest()->getParam('store_id');
        $store = $storeId > 0 ? $this->storeManager->getStore($storeId) : $this->storeManager->getDefaultStoreView();
        $begun = $this->connection->begin((int) $store->getId());
        $query = http_build_query([
            'platform' => 'magento',
            'site' => rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/'),
            'callback' => $this->getUrl('chooza_arc/connect/back'),
            'state' => $begun['state'],
            'key' => $begun['public'],
        ], '', '&', PHP_QUERY_RFC3986);
        return $this->resultRedirectFactory->create()
            ->setUrl($this->config->apiBase() . '/connect/extension?' . $query);
    }
}
