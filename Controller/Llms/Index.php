<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Llms;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The llms.txt text (plain text, with our header so the live check knows it's ours).
 */
class Index implements HttpGetActionInterface
{
    /**
     * @var RawFactory
     */
    private $rawFactory;

    /**
     * @var ForwardFactory
     */
    private $forwardFactory;

    /**
     * @var Service
     */
    private $llms;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param RawFactory $rawFactory Raw results.
     * @param ForwardFactory $forwardFactory Forwards.
     * @param Service $llms llms.txt.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(
        RawFactory $rawFactory,
        ForwardFactory $forwardFactory,
        Service $llms,
        StoreManagerInterface $storeManager
    ) {
        $this->rawFactory = $rawFactory;
        $this->forwardFactory = $forwardFactory;
        $this->llms = $llms;
        $this->storeManager = $storeManager;
    }

    /**
     * The text, or "not found" when llms.txt is off or something else provides it.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $store = $this->storeManager->getStore();
        if (!$this->llms->isEnabled((int) $store->getId()) || $this->llms->conflicts($store, false) !== []) {
            return $this->forwardFactory->create()->forward('noroute');
        }
        $result = $this->rawFactory->create();
        $result->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
        $result->setHeader(Service::HEADER, '1', true);
        $result->setHeader('Cache-Control', 'public, max-age=3600', true);
        $result->setContents($this->llms->text($store));
        return $result;
    }
}
