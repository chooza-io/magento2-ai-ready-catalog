<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Feed;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "New feed address": the store view's feed moves to a new random address and the old one
 * stops working (for an address that was shared by mistake).
 */
class Regenerate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::feed';

    /**
     * @var Builder
     */
    private $builder;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Context $context Context.
     * @param Builder $builder Feeds.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(Context $context, Builder $builder, StoreManagerInterface $storeManager)
    {
        parent::__construct($context);
        $this->builder = $builder;
        $this->storeManager = $storeManager;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        try {
            $store = $this->storeManager->getStore((int) $this->getRequest()->getParam('store'));
            $url = $this->builder->regenerate($store);
            if ($url !== '') {
                $this->messageManager->addSuccessMessage(
                    __('The feed has a new address. The old address no longer works.')
                );
            }
        } catch (NoSuchEntityException $e) {
            $this->messageManager->addErrorMessage(__('That store view no longer exists.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
