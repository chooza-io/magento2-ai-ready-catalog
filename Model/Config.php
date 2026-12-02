<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\State;
use Magento\Store\Model\ScopeInterface;

/**
 * The module's settings (Stores › Configuration › Catalog › Chooza AI-Ready Catalog).
 */
class Config
{
    public const FEED_SELLER_NAME = 'chooza_arc/feed/seller_name';
    public const FEED_SELLER_URL = 'chooza_arc/feed/seller_url';
    public const FEED_STORE_COUNTRY = 'chooza_arc/feed/store_country';
    public const FEED_TARGET_COUNTRIES = 'chooza_arc/feed/target_countries';
    public const FEED_PUBLIC = 'chooza_arc/feed/public_url';
    public const MAP_PREFIX = 'chooza_arc/mapping/';
    public const LLMS_ENABLED = 'chooza_arc/llms/enabled';
    public const LLMS_DESCRIPTION = 'chooza_arc/llms/description';
    public const LLMS_CATEGORIES = 'chooza_arc/llms/categories';
    public const LLMS_PAGES = 'chooza_arc/llms/pages';
    public const CONNECT_STORE = 'chooza_arc/connect/store_id';
    /** Chooza's address: https://chooza.io. */
    public const CHOOZA = 'https://chooza.io';
    /** Override in app/etc/env.php: 'chooza_arc' => ['api_base' => ...] (a test setup). */
    public const ENV_API_BASE = 'chooza_arc/api_base';
    /** Override in the database, used in developer mode only. */
    public const API_BASE = 'chooza_arc/connect/api_base';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param ScopeConfigInterface $scopeConfig Magento's configuration.
     * @param DeploymentConfig $deploymentConfig app/etc/env.php.
     * @param State $appState Application mode.
     */
    public function __construct(ScopeConfigInterface $scopeConfig, DeploymentConfig $deploymentConfig, State $appState)
    {
        $this->scopeConfig = $scopeConfig;
        $this->deploymentConfig = $deploymentConfig;
        $this->appState = $appState;
    }

    /**
     * A store view's value.
     *
     * @param string $path Config path.
     * @param int|null $storeId Store view (null: the current one).
     * @return string
     */
    public function value(string $path, ?int $storeId = null): string
    {
        return trim((string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));
    }

    /**
     * A store view's yes/no value.
     *
     * @param string $path Config path.
     * @param int|null $storeId Store view (null: the current one).
     * @return bool
     */
    public function flag(string $path, ?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * A store view's comma-separated list.
     *
     * @param string $path Config path.
     * @param int|null $storeId Store view (null: the current one).
     * @return array
     */
    public function list(string $path, ?int $storeId = null): array
    {
        $value = $this->value($path, $storeId);
        return $value === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }

    /**
     * The attribute chosen for brand, gtin or mpn ('' = read the usual attributes).
     *
     * @param string $field brand, gtin or mpn.
     * @param int $storeId Store view.
     * @return string
     */
    public function mapping(string $field, int $storeId): string
    {
        return $this->value(self::MAP_PREFIX . $field, $storeId);
    }

    /**
     * Chooza's address, without a trailing slash: https://chooza.io. Only app/etc/env.php can
     * point it elsewhere (a test setup), or the database in developer mode; a database value
     * on a live store (an admin, a script, a leaked database) is ignored, so signed product
     * data and the Connect redirect can't be sent to another host.
     *
     * @return string
     */
    public function apiBase(): string
    {
        $env = trim((string) $this->deploymentConfig->get(self::ENV_API_BASE));
        if ($this->isHttpUrl($env)) {
            return rtrim($env, '/');
        }
        if ($this->appState->getMode() === State::MODE_DEVELOPER) {
            $base = trim((string) $this->scopeConfig->getValue(self::API_BASE));
            if ($this->isHttpUrl($base)) {
                return rtrim($base, '/');
            }
        }
        return self::CHOOZA;
    }

    /**
     * Whether a value is an http(s) address with a host.
     *
     * @param string $value The value.
     * @return bool
     */
    private function isHttpUrl(string $value): bool
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- parsing an address, no I/O.
        $parts = $value === '' ? false : parse_url($value);
        return is_array($parts)
            && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && ($parts['host'] ?? '') !== '';
    }

    /**
     * The OpenAI feed settings of a store view.
     *
     * @param int $storeId Store view.
     * @return array seller_name, seller_url, store_country, target_countries, public_url.
     */
    public function feed(int $storeId): array
    {
        return [
            'seller_name' => $this->value(self::FEED_SELLER_NAME, $storeId),
            'seller_url' => $this->value(self::FEED_SELLER_URL, $storeId),
            'store_country' => strtoupper($this->value(self::FEED_STORE_COUNTRY, $storeId)),
            'target_countries' => array_map('strtoupper', $this->list(self::FEED_TARGET_COUNTRIES, $storeId)),
            'public_url' => $this->flag(self::FEED_PUBLIC, $storeId),
        ];
    }
}
