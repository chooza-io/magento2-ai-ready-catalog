<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Feed;

use Chooza\AiReadyCatalog\Model\Changes;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\FlagManager;

/**
 * "Rebuild now": the feeds are rebuilt by cron within 10 minutes (not in this request,
 * which a large catalog could time out).
 */
class Rebuild extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::feed';

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @param Context $context Context.
     * @param FlagManager $flags Saved state.
     */
    public function __construct(Context $context, FlagManager $flags)
    {
        parent::__construct($context);
        $this->flags = $flags;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $this->flags->saveFlag(Changes::FEED_DIRTY_FLAG, time());
        $this->messageManager->addSuccessMessage(__('The feeds will be rebuilt within 10 minutes.'));
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
