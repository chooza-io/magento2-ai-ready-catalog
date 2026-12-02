<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Config\Backend;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "Serve llms.txt": turning it on first reads /llms.txt of every store view in that scope
 * over HTTP, and stays off (with the reasons) if anything else already provides llms.txt.
 */
class LlmsEnabled extends Value
{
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
     * @param Registry $registry Registry.
     * @param ScopeConfigInterface $config Configuration.
     * @param TypeListInterface $cacheTypeList Caches.
     * @param Service $llms llms.txt.
     * @param StoreManagerInterface $storeManager Store views.
     * @param AbstractResource|null $resource Resource.
     * @param AbstractDb|null $resourceCollection Collection.
     * @param array $data Data.
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        Service $llms,
        StoreManagerInterface $storeManager,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->llms = $llms;
        $this->storeManager = $storeManager;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Refuses to turn llms.txt on where something else provides it.
     *
     * @return $this
     * @throws LocalizedException With the reasons, per store view.
     */
    public function beforeSave()
    {
        if ((int) $this->getValue() === 1 && $this->isValueChanged()) {
            $reasons = [];
            foreach ($this->stores() as $store) {
                $this->llms->checkNow($store);
                foreach ($this->llms->conflicts($store) as $code => $reason) {
                    $check = $this->llms->lastCheck((int) $store->getId());
                    $link = $code === 'served' ? ' ' . (string) $check['url'] : '';
                    $reasons[] = $store->getName() . ': ' . $reason . $link;
                }
            }
            if ($reasons !== []) {
                throw new LocalizedException(__(
                    'llms.txt stays off: something else already provides it. %1',
                    implode(' ', $reasons)
                ));
            }
        }
        return parent::beforeSave();
    }

    /**
     * The active store views this setting applies to.
     *
     * @return array
     */
    private function stores(): array
    {
        $scope = (string) $this->getScope();
        $id = (int) $this->getScopeId();
        $out = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            $applies = ($scope === ScopeInterface::SCOPE_STORES && (int) $store->getId() === $id)
                || ($scope === ScopeInterface::SCOPE_WEBSITES && (int) $store->getWebsiteId() === $id)
                || ($scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT || $scope === '');
            if ($applies) {
                $out[] = $store;
            }
        }
        return $out;
    }
}
