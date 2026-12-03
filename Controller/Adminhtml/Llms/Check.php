<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Llms;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "Check for another llms.txt again": reads /llms.txt of every active store view over HTTP.
 * POST with the form key only: it makes requests and saves what it found.
 */
class Check extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::config';

    /**
     * @var Service
     */
    private $llms;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Context $context Context.
     * @param Service $llms llms.txt.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(Context $context, Service $llms, StoreManagerInterface $storeManager)
    {
        parent::__construct($context);
        $this->llms = $llms;
        $this->storeManager = $storeManager;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        foreach ($this->storeManager->getStores(false) as $store) {
            if ($store->getIsActive()) {
                $this->llms->checkNow($store);
            }
        }
        $this->messageManager->addSuccessMessage(__('Checked /llms.txt again for every store view.'));
        return $this->resultRedirectFactory->create()->setPath(
            'adminhtml/system_config/edit',
            ['section' => 'chooza_arc']
        );
    }
}
