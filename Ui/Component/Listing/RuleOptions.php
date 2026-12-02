<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Ui\Component\Listing;

use Chooza\AiReadyCatalog\Model\Quality\EvaluatorProvider;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * The rules, for the report's "Issue" filter: each rule's issue in words ("Title missing").
 */
class RuleOptions implements OptionSourceInterface
{
    /**
     * @var EvaluatorProvider
     */
    private $evaluators;

    /**
     * @param EvaluatorProvider $evaluators The shared rules.
     */
    public function __construct(EvaluatorProvider $evaluators)
    {
        $this->evaluators = $evaluators;
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->evaluators->get()->rules() as $rule) {
            $options[] = ['value' => (string) $rule['id'], 'label' => __((string) ($rule['issue'] ?? $rule['label']))];
        }
        return $options;
    }

    /**
     * Rule id to its issue in words.
     *
     * @return array
     */
    public function labels(): array
    {
        $out = [];
        foreach ($this->toOptionArray() as $option) {
            $out[$option['value']] = (string) $option['label'];
        }
        return $out;
    }
}
