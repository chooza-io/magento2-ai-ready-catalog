<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Controller\Connect;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Chooza's domain check: GET /chooza_arc/connect/verify?connection=…&challenge=…
 *
 * Public on purpose (Chooza calls it). It signs only during a connect started from this
 * store's admin (30 minutes), or for this store's own live connection.
 */
class Verify implements HttpGetActionInterface
{
    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var JsonFactory
     */
    private $jsonFactory;

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @param RequestInterface $request The request.
     * @param JsonFactory $jsonFactory JSON results.
     * @param Connection $connection The connection.
     */
    public function __construct(RequestInterface $request, JsonFactory $jsonFactory, Connection $connection)
    {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->connection = $connection;
    }

    /**
     * The signature, 400 for a malformed request, 404 when there is nothing to sign with.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $connection = (string) $this->request->getParam('connection');
        $challenge = (string) $this->request->getParam('challenge');
        if (!preg_match('/^[0-9a-f-]{36}$/', $connection) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $challenge)) {
            return $result->setHttpResponseCode(400)->setData(['error' => 'bad_request']);
        }
        $signature = $this->connection->signChallenge($connection, $challenge);
        if ($signature === null) {
            return $result->setHttpResponseCode(404)->setData(['error' => 'not_found']);
        }
        return $result->setData(['signature' => $signature]);
    }
}
