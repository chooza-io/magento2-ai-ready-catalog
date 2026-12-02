<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Feed;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Downloads a store view's feed file (JSONL).
 */
class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::feed';

    /**
     * @var FileFactory
     */
    private $fileFactory;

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
     * @param FileFactory $fileFactory Downloads.
     * @param Builder $builder The feed.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(
        Context $context,
        FileFactory $fileFactory,
        Builder $builder,
        StoreManagerInterface $storeManager
    ) {
        parent::__construct($context);
        $this->fileFactory = $fileFactory;
        $this->builder = $builder;
        $this->storeManager = $storeManager;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $store = $this->storeManager->getStore((int) $this->getRequest()->getParam('store'));
        $status = $this->builder->status((int) $store->getId());
        if (empty($status['file'])) {
            $this->messageManager->addErrorMessage(__('This feed hasn\'t been built yet.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        return $this->fileFactory->create(
            'openai-feed-' . $store->getCode() . '.jsonl',
            ['type' => 'filename', 'value' => (string) $status['file']],
            DirectoryList::VAR_DIR,
            'application/x-ndjson'
        );
    }
}
