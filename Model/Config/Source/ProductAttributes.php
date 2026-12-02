<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Config\Source;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Product attributes a brand, GTIN or MPN can be read from (text and option attributes).
 */
class ProductAttributes implements OptionSourceInterface
{
    /**
     * @var CollectionFactory
     */
    private $collectionFactory;

    /**
     * @param CollectionFactory $collectionFactory Product attributes.
     */
    public function __construct(CollectionFactory $collectionFactory)
    {
        $this->collectionFactory = $collectionFactory;
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        $options = [['value' => '', 'label' => __('Read the usual attributes')]];
        $collection = $this->collectionFactory->create()
            ->addFieldToFilter('frontend_input', ['in' => ['text', 'select', 'multiselect']])
            ->setOrder('frontend_label', 'ASC');
        foreach ($collection as $attribute) {
            $code = (string) $attribute->getAttributeCode();
            $label = (string) $attribute->getFrontendLabel();
            $options[] = ['value' => $code, 'label' => ($label !== '' ? $label : $code) . ' (' . $code . ')'];
        }
        return $options;
    }
}
