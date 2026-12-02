<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\ViewModel;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The feed page: each store view's feed, its settings and the rows left out, by reason.
 */
class Feed implements ArgumentInterface
{
    /** Why rows are left out, in words, with what to fix. */
    public const REASONS = [
        'no_title' => 'No title',
        'title_too_long' => 'Title longer than 150 characters',
        'no_description' => 'No description',
        'description_too_long' => 'Description longer than 5,000 characters',
        'no_link' => 'No product page address',
        'no_brand' => 'No brand (set a brand attribute, or choose one in the settings)',
        'no_seller_name' => 'No seller name (settings)',
        'no_image' => 'No main image',
        'no_availability' => 'No stock status',
        'no_currency' => 'No valid currency',
        'no_price' => 'No price above zero',
        'no_target_countries' => 'No target countries (settings)',
        'no_store_country' => 'No store country (settings)',
        'variation_any' => 'A variation option set to "Any"',
    ];

    /** How to fix each reason (never by filling in a placeholder). */
    public const FIXES = [
        'no_title' => 'Give each product a name.',
        'title_too_long' => 'Shorten product names to 150 characters or fewer.',
        'no_description' => 'Add a description to each product.',
        'description_too_long' => 'Shorten descriptions to 5,000 characters or fewer.',
        'no_link' => 'Check that the product is visible in the catalog and has a URL key.',
        'no_brand' => 'Fill in a brand attribute on your products, or choose the attribute that holds '
            . 'your brands in the settings (Where brand, GTIN and MPN come from).',
        'no_seller_name' => 'Enter a seller name in the feed settings.',
        'no_image' => 'Set a base image on each product.',
        'no_availability' => 'Set a stock status on each product.',
        'no_currency' => 'Check the store view\'s currency (Stores › Configuration › General › Currency Setup).',
        'no_price' => 'Set a price above zero.',
        'no_target_countries' => 'Enter target countries in the feed settings.',
        'no_store_country' => 'Enter your store country in the feed settings.',
        'variation_any' => 'Set each variation\'s options to exact values.',
    ];

    /**
     * @var Builder
     */
    private $builder;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param Builder $builder The feed.
     * @param StoreManagerInterface $storeManager Store views.
     */
    public function __construct(Builder $builder, StoreManagerInterface $storeManager)
    {
        $this->builder = $builder;
        $this->storeManager = $storeManager;
    }

    /**
     * Every active store view with its feed status and settings.
     *
     * @return array
     */
    public function stores(): array
    {
        $out = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            $out[] = [
                'id' => (int) $store->getId(),
                'name' => $store->getWebsite()->getName() . ' › ' . $store->getName(),
                'status' => $this->builder->status((int) $store->getId()),
                'settings' => $this->builder->settings($store),
            ];
        }
        return $out;
    }

    /**
     * When most rows are left out: the main reason, its row count and how to fix it.
     *
     * @param array $status A store view's feed status.
     * @return array|null reason, count, excluded, total; null when most rows are in the feed.
     */
    public function lead(array $status): ?array
    {
        $reasons = (array) ($status['reasons'] ?? []);
        $excluded = (int) ($status['excluded'] ?? 0);
        $rows = (int) ($status['rows'] ?? 0);
        if ($reasons === [] || $excluded <= $rows) {
            return null;
        }
        arsort($reasons);
        $main = (string) array_key_first($reasons);
        return [
            'reason' => $main,
            'count' => (int) $reasons[$main],
            'excluded' => $excluded,
            'total' => $excluded + $rows,
        ];
    }
}
