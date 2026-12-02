<?php
/**
 * AI-Ready Catalog by Chooza.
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
}
