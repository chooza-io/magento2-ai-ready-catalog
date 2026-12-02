<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Config\Source;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Active categories with products, for llms.txt: "Root › Men › Tops", largest first.
 */
class Categories implements OptionSourceInterface
{
    private const MAX = 300;

    /**
     * @var CollectionFactory
     */
    private $collectionFactory;

    /**
     * @param CollectionFactory $collectionFactory Categories.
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
        $collection = $this->collectionFactory->create()
            ->addAttributeToSelect('name')
            ->addAttributeToFilter('level', ['gt' => 1])
            ->addAttributeToFilter('is_active', 1);
        $collection->setLoadProductCount(true);
        $names = [];
        $rows = [];
        foreach ($collection as $category) {
            $names[(int) $category->getId()] = (string) $category->getName();
            $rows[] = $category;
        }
        usort($rows, static function ($a, $b): int {
            return (int) $b->getProductCount() <=> (int) $a->getProductCount();
        });
        $options = [];
        foreach (array_slice($rows, 0, self::MAX) as $category) {
            $path = [];
            foreach (array_slice(explode('/', (string) $category->getPath()), 1) as $id) {
                if (isset($names[(int) $id])) {
                    $path[] = $names[(int) $id];
                }
            }
            $options[] = [
                'value' => (string) $category->getId(),
                'label' => implode(' › ', $path) . ' (' . (int) $category->getProductCount() . ')',
            ];
        }
        return $options;
    }
}
