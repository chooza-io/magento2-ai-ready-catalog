<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Report;

use Chooza\AiReadyCatalog\Model\Scan\Scanner;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * "Scan now": queues a full scan (it runs in the background through cron).
 */
class Scan extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::report';

    /**
     * @var Scanner
     */
    private $scanner;

    /**
     * @param Context $context Context.
     * @param Scanner $scanner The scan.
     */
    public function __construct(Context $context, Scanner $scanner)
    {
        parent::__construct($context);
        $this->scanner = $scanner;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        if ($this->scanner->start()) {
            $this->messageManager->addSuccessMessage(
                __('Scan queued. It runs in the background with Magento\'s cron; this page shows it when it\'s done.')
            );
        } else {
            $this->messageManager->addNoticeMessage(__('A scan is already running.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
