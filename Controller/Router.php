<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Framework\App\Action\Forward;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Answers /llms.txt, only when the merchant turned it on for this store view and nothing
 * else provides it (as Magento's own robots.txt router does). Otherwise the request goes on
 * to the next router, unchanged.
 */
class Router implements RouterInterface
{
    /**
     * @var ActionFactory
     */
    private $actionFactory;

    /**
     * @var Service
     */
    private $llms;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param ActionFactory $actionFactory Actions.
     * @param Service $llms llms.txt.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(ActionFactory $actionFactory, Service $llms, StoreManagerInterface $storeManager)
    {
        $this->actionFactory = $actionFactory;
        $this->llms = $llms;
        $this->storeManager = $storeManager;
    }

    /**
     * Matches /llms.txt.
     *
     * @param RequestInterface $request The request.
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        if (trim((string) $request->getPathInfo(), '/') !== 'llms.txt') {
            return null;
        }
        // Already forwarded to our controller: the path is still llms.txt, so without this the
        // router matches on every pass ("Front controller reached 100 router match iterations").
        if ($request->getModuleName() === 'chooza_arc') {
            return null;
        }
        $store = $this->storeManager->getStore();
        if (!$this->llms->isEnabled((int) $store->getId()) || $this->llms->conflicts($store, false) !== []) {
            return null;
        }
        $request->setModuleName('chooza_arc')->setControllerName('llms')->setActionName('index');
        return $this->actionFactory->create(Forward::class);
    }
}
