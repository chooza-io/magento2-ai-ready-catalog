<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Ui\Component\Listing\Column;

use Chooza\AiReadyCatalog\Ui\Component\Listing\RuleOptions;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * The issues of a product in words ("Brand missing, GTIN invalid"), from ",rule,rule,".
 */
class Issues extends Column
{
    /**
     * @var RuleOptions
     */
    private $rules;

    /**
     * @param ContextInterface $context Context.
     * @param UiComponentFactory $uiComponentFactory Components.
     * @param RuleOptions $rules Rule labels.
     * @param array $components Components.
     * @param array $data Data.
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        RuleOptions $rules,
        array $components = [],
        array $data = []
    ) {
        $this->rules = $rules;
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritdoc
     */
    public function prepareDataSource(array $dataSource)
    {
        $labels = $this->rules->labels();
        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] ?? [] as $i => $item) {
            $words = [];
            foreach (array_filter(explode(',', (string) ($item['issue_rules'] ?? ''))) as $rule) {
                $words[] = $labels[$rule] ?? $rule;
            }
            $dataSource['data']['items'][$i][$name] = implode(', ', $words);
        }
        return $dataSource;
    }
}
