<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Config\Source;

use Magento\Cms\Model\Config\Source\Page;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * The CMS pages llms.txt can list: Magento's page picker without its system pages (the 404
 * page, the "enable cookies" page and the home page, which llms.txt always lists anyway).
 */
class LlmsPages implements OptionSourceInterface
{
    /** Magento's own system pages, by identifier. */
    public const SYSTEM = ['no-route', 'enable-cookies', 'home'];

    /** Settings that name a system page (each store view may pick another one). */
    public const SYSTEM_SETTINGS = [
        'web/default/cms_home_page',
        'web/default/cms_no_route',
        'web/default/cms_no_cookies',
    ];

    /**
     * @var Page
     */
    private $pages;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param Page $pages Magento's page picker.
     * @param ScopeConfigInterface $scopeConfig Configuration.
     */
    public function __construct(Page $pages, ScopeConfigInterface $scopeConfig)
    {
        $this->pages = $pages;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        $system = $this->systemPages(null);
        $out = [];
        foreach ($this->pages->toOptionArray() as $option) {
            if (!in_array(self::identifier((string) $option['value']), $system, true)) {
                $out[] = $option;
            }
        }
        return $out;
    }

    /**
     * Identifiers of the system pages, for one store view or (null) as set by default.
     *
     * @param int|null $storeId Store view.
     * @return string[]
     */
    public function systemPages(?int $storeId): array
    {
        $out = self::SYSTEM;
        foreach (self::SYSTEM_SETTINGS as $path) {
            $value = $storeId === null
                ? $this->scopeConfig->getValue($path)
                : $this->scopeConfig->getValue($path, 'store', $storeId);
            if (is_string($value) && $value !== '') {
                $out[] = self::identifier($value);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * A picker value's page identifier: "identifier", or "identifier|id" for a repeated one.
     *
     * @param string $value Picker value.
     * @return string
     */
    public static function identifier(string $value): string
    {
        return (string) strtok($value, '|');
    }
}
