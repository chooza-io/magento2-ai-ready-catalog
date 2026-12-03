<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\LlmsTxt;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;

/**
 * Magento modules known to serve llms.txt, each checked against its own code: its exact
 * module name, and the settings that turn its llms.txt on, read for the store view as the
 * module itself reads them. No name matching. Paid modules whose code we can't read are
 * left to the file check and the live check.
 */
class KnownModules
{
    /**
     * Module name => [label, settings that must all be on, settings that must all be off].
     */
    public const MODULES = [
        // mage-os/module-llm-txt 0.2.2: Config/Config.php, default off.
        'MageOS_LlmTxt' => ['Mage-OS llms.txt', ['llmtxt/general/enabled'], []],
        // angeo/module-llms-txt 5.2.0: Model/Config.php.
        'Angeo_LlmsTxt' => [
            'Angeo LlmsTxt',
            ['angeo_llms/general/enabled', 'angeo_llms/formats/generate_llms_txt'],
            ['angeo_llms/general/exclude_store'],
        ],
        // rkd/module-llms-txt 1.0.0: Model/Config.php.
        'RKD_LlmsTxt' => ['RKD LLMs.txt', ['rkd_llmstxt/general/enabled'], []],
        // yu-dev/module-llms-txt 1.0.1: Model/Config.php.
        'Yu_LlmsTxt' => ['Yu LlmsTxt', ['yu_llmstxt/general/enabled'], []],
        // mage2kishan/module-llms-txt 1.5.8: Model/LlmsTxt/Builder.php.
        'Panth_LlmsTxt' => ['Panth LLMs.txt', ['panth_llms_txt/llms_txt/enabled'], []],
        // get-crawly/magento2-crawly 1.1.0: Model/Config.php.
        'Limely_Crawly' => ['Crawly', ['limely_crawly/llmstxt/enabled'], []],
        // epuzzle/magento2-module-llmstxt 1.0.0: Model/ConfigProvider.php.
        'EPuzzle_LLMsTxt' => ['ePuzzle LLMs.txt', ['epuzzle_llmstxt/general/is_on'], []],
    ];

    /**
     * Known modules that add their own URL rewrite for llms.txt when installed, whatever their
     * setting: module name => the start of the rewrite's target. Such a rewrite is theirs, and
     * their setting (above) decides, not the rewrite.
     */
    public const ROUTES = [
        // mage2kishan/module-llms-txt 1.5.8: Setup/Patch/Data/InstallLlmsFullUrlRewrite.php.
        'Panth_LlmsTxt' => 'panth_llms/',
    ];

    /**
     * @var Manager
     */
    private $moduleManager;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param Manager $moduleManager Enabled modules.
     * @param ScopeConfigInterface $scopeConfig Configuration.
     */
    public function __construct(Manager $moduleManager, ScopeConfigInterface $scopeConfig)
    {
        $this->moduleManager = $moduleManager;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Whether a URL rewrite for llms.txt belongs to an installed known module (see ROUTES).
     *
     * @param string $targetPath The rewrite's target.
     * @return bool
     */
    public function ownsRewrite(string $targetPath): bool
    {
        foreach (self::ROUTES as $module => $route) {
            if (strpos(ltrim($targetPath, '/'), $route) === 0 && $this->moduleManager->isEnabled($module)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The known module whose llms.txt is on for a store view ('' when none is).
     *
     * @param int $storeId Store view.
     * @return string Its name, for the message.
     */
    public function serving(int $storeId): string
    {
        foreach (self::MODULES as $module => [$label, $on, $off]) {
            if (!$this->moduleManager->isEnabled($module)) {
                continue;
            }
            $serving = true;
            foreach ($on as $path) {
                $serving = $serving && $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
            }
            foreach ($off as $path) {
                $serving = $serving && !$this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
            }
            if ($serving) {
                return $label;
            }
        }
        return '';
    }
}
