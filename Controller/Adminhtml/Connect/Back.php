<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Adminhtml\Connect;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;

/**
 * Back from chooza.io (an external redirect: the random state, checked here, protects it).
 */
class Back extends Action implements HttpGetActionInterface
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
     * @var Summary
     */
    private $summary;

    /**
     * @param Context $context Context.
     * @param Connection $connection The connection.
     * @param Sync $sync The sync.
     * @param Summary $summary The report.
     */
    public function __construct(Context $context, Connection $connection, Sync $sync, Summary $summary)
    {
        parent::__construct($context);
        $this->connection = $connection;
        $this->sync = $sync;
        $this->summary = $summary;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index');
        $request = $this->getRequest();
        $state = (string) $request->getParam('state');
        if (!$this->connection->isPendingState($state)) {
            $this->messageManager->addErrorMessage(
                __('That connection attempt expired or did not come from this store. Please click Connect again.')
            );
            return $redirect;
        }
        $error = (string) $request->getParam('chooza_error');
        if ($error !== '') {
            $this->connection->cancel();
            $this->messageManager->addErrorMessage($this->errorMessage($error));
            return $redirect;
        }
        $connected = $this->connection->complete(
            $state,
            (string) $request->getParam('connection'),
            (string) $request->getParam('verified') === '1'
        );
        if (!$connected) {
            $this->messageManager->addErrorMessage(__('Chooza sent back an unexpected answer. Please try again.'));
            return $redirect;
        }
        $this->sync->stop();
        $this->sync->startFull();
        $storeId = (int) $this->connection->state()['store_id'];
        $this->connection->request('POST', '/connect-stats', [
            'products' => $this->sync->catalogTotal(),
            'score' => $this->summary->summary($storeId)['score'],
        ]);
        $this->messageManager->addSuccessMessage(
            __('Connected to Chooza. Your products are being sent now, in-stock products first.')
        );
        return $redirect;
    }

    /**
     * What a refused connect means, in words (Chooza sends a code back).
     *
     * @param string $code Chooza's code.
     * @return \Magento\Framework\Phrase
     */
    private function errorMessage(string $code)
    {
        switch ($code) {
            case 'cancelled':
                return __('Connecting was cancelled. Nothing was sent to Chooza.');
            case 'domain_taken':
                return __(
                    'This website is already connected to another Chooza account. '
                    . 'If it is yours, sign in with that account, or contact Chooza.'
                );
            case 'key_used':
                return __('That connect link was already used. Click Connect to Chooza again to start a new one.');
            case 'too_many_attempts':
                return __('Too many connect attempts in the last hour. Please try again later.');
            default:
                return __('Chooza could not connect this store. Please try again.');
        }
    }
}
