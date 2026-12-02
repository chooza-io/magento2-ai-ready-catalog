<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Catalog › AI-Ready Catalog by Chooza › Connect to Chooza.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::connect';

    /**
     * @var PageFactory
     */
    private $pageFactory;

    /**
     * @param Context $context Context.
     * @param PageFactory $pageFactory Pages.
     */
    public function __construct(Context $context, PageFactory $pageFactory)
    {
        parent::__construct($context);
        $this->pageFactory = $pageFactory;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('Chooza_AiReadyCatalog::connect');
        $page->getConfig()->getTitle()->prepend(__('Connect to Chooza'));
        return $page;
    }
}
