<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Connect;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Disconnect. With "Delete my products on Chooza" ticked, Chooza deletes them; otherwise they
 * are hidden from the assistant and kept, and come back on a reconnect.
 */
class Disconnect extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Chooza_AiReadyCatalog::connect';

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @var Sync
     */
    private $sync;

    /**
     * @param Context $context Context.
     * @param Connection $connection The connection.
     * @param Sync $sync The sync.
     */
    public function __construct(Context $context, Connection $connection, Sync $sync)
    {
        parent::__construct($context);
        $this->connection = $connection;
        $this->sync = $sync;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index');
        $delete = (bool) $this->getRequest()->getParam('delete_data');
        if ($this->connection->state()['id'] !== '') {
            $result = $this->connection->request('POST', '/disconnect', ['deleteData' => $delete]);
            $gone = array_merge(Connection::KEY_ERRORS, ['missing_key']);
            if (!$result['ok'] && !in_array($result['error'], $gone, true)) {
                $this->messageManager->addErrorMessage(
                    __('We couldn\'t reach Chooza, so nothing changed. Please try again in a few minutes.')
                );
                return $redirect;
            }
        }
        $this->sync->stop();
        $this->connection->forget();
        $this->messageManager->addSuccessMessage($delete
            ? __('Disconnected. Chooza is deleting the products it had from your store.')
            : __(
                'Disconnected. Your products are hidden from the Chooza assistant and kept; '
                . 'they come back if you reconnect.'
            ));
        return $redirect;
    }
}
