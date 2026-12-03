<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Report;

/**
 * A product's issues as the report stores them (",brand_present,gtin_valid,"), in words.
 */
class IssueList
{
    /**
     * The issues in words, in stored order ("Brand missing, GTIN invalid").
     *
     * @param mixed $stored The stored list.
     * @param array $labels Rule id to its issue in words.
     * @return string
     */
    public function words($stored, array $labels): string
    {
        $words = [];
        foreach (array_filter(explode(',', (string) $stored)) as $rule) {
            $words[] = (string) ($labels[$rule] ?? $rule);
        }
        return implode(', ', $words);
    }
}
