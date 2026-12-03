<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\LlmsTxt;

use Chooza\AiReadyCatalog\Model\Config;
use Chooza\AiReadyCatalog\Model\Product\Mapper;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Chooza\AiReadyCatalog\Model\Config\Source\LlmsPages;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Math\Random;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;

/**
 * llms.txt (opt-in, off by default, per store view): the store's description, the category
 * pages and CMS pages the merchant picks. Never replaces another llms.txt: a physical file,
 * a known module's llms.txt, a URL rewrite for llms.txt, or anything that already answers at
 * /llms.txt stops it, with the reason. The same rules as the WooCommerce plugin.
 */
class Service
{
    public const CHECK_FLAG = 'chooza_arc_llms_check';
    /** Header on our own answer, so a loopback read can tell ours from someone else's. */
    public const HEADER = 'X-Chooza-Llms';

    /**
     * @var Config
     */
    private $config;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Format
     */
    private $format;

    /**
     * @var KnownModules
     */
    private $knownModules;

    /**
     * @var DirectoryList
     */
    private $directories;

    /**
     * @var File
     */
    private $file;

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var CurlFactory
     */
    private $curlFactory;

    /**
     * @var Random
     */
    private $random;

    /**
     * @var CategoryCollectionFactory
     */
    private $categories;

    /**
     * @var PageCollectionFactory
     */
    private $pages;

    /**
     * @var Mapper
     */
    private $mapper;

    /**
     * @var LlmsPages
     */
    private $pagePicker;

    /**
     * @param Config $config The module's settings.
     * @param ScopeConfigInterface $scopeConfig Magento's configuration.
     * @param Format $format The text format.
     * @param KnownModules $knownModules Other llms.txt modules.
     * @param DirectoryList $directories Magento's folders.
     * @param File $file Files.
     * @param ResourceConnection $resource Database.
     * @param FlagManager $flags Saved checks.
     * @param CurlFactory $curlFactory HTTP client.
     * @param Random $random Random path for the probe.
     * @param CategoryCollectionFactory $categories Categories.
     * @param PageCollectionFactory $pages CMS pages.
     * @param Mapper $mapper Plain text helper.
     * @param LlmsPages $pagePicker The page picker (it knows the system pages).
     */
    public function __construct(
        Config $config,
        ScopeConfigInterface $scopeConfig,
        Format $format,
        KnownModules $knownModules,
        DirectoryList $directories,
        File $file,
        ResourceConnection $resource,
        FlagManager $flags,
        CurlFactory $curlFactory,
        Random $random,
        CategoryCollectionFactory $categories,
        PageCollectionFactory $pages,
        Mapper $mapper,
        LlmsPages $pagePicker
    ) {
        $this->config = $config;
        $this->scopeConfig = $scopeConfig;
        $this->format = $format;
        $this->knownModules = $knownModules;
        $this->directories = $directories;
        $this->file = $file;
        $this->resource = $resource;
        $this->flags = $flags;
        $this->curlFactory = $curlFactory;
        $this->random = $random;
        $this->categories = $categories;
        $this->pages = $pages;
        $this->mapper = $mapper;
        $this->pagePicker = $pagePicker;
    }

    /**
     * Whether the merchant turned llms.txt on for a store view.
     *
     * @param int $storeId Store view.
     * @return bool
     */
    public function isEnabled(int $storeId): bool
    {
        return $this->config->flag(Config::LLMS_ENABLED, $storeId);
    }

    /**
     * The llms.txt text of a store view.
     *
     * @param StoreInterface $store Store view.
     * @return string
     */
    public function text(StoreInterface $store): string
    {
        $storeId = (int) $store->getId();
        $base = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        $description = $this->config->value(Config::LLMS_DESCRIPTION, $storeId);
        if ($description === '') {
            $description = (string) $this->scopeConfig->getValue(
                'design/head/default_description',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }
        $name = (string) $this->scopeConfig->getValue(
            'general/store_information/name',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $pages = [['label' => (string) __('Home'), 'url' => $base]];
        // Never a system page (404, "enable cookies", the home page again), even one picked
        // before the picker left them out.
        $identifiers = array_diff(
            array_map([$this->pagePicker, 'identifier'], $this->config->list(Config::LLMS_PAGES, $storeId)),
            $this->pagePicker->systemPages($storeId)
        );
        if ($identifiers !== []) {
            $collection = $this->pages->create()
                ->addStoreFilter($storeId)
                ->addFieldToFilter('is_active', 1)
                ->addFieldToFilter('identifier', ['in' => array_values(array_unique($identifiers))]);
            foreach ($collection as $page) {
                $pages[] = [
                    'label' => $this->mapper->plain($page->getTitle()),
                    'url' => $base . ltrim((string) $page->getIdentifier(), '/'),
                ];
            }
        }
        $links = [];
        $categoryIds = array_map('intval', $this->config->list(Config::LLMS_CATEGORIES, $storeId));
        if ($categoryIds !== []) {
            // Only this store view's own category tree: a category picked at default scope
            // from another website's tree is never listed here.
            $root = $store instanceof Store ? (int) $store->getRootCategoryId() : 0;
            $collection = $this->categories->create()
                ->setStoreId($storeId)
                ->addAttributeToSelect(['name', 'url_key', 'url_path'])
                ->addAttributeToFilter('is_active', 1)
                ->addPathsFilter('1/' . $root . '/')
                ->addIdFilter($categoryIds)
                ->addUrlRewriteToResult();
            foreach ($collection as $category) {
                $links[] = [
                    'label' => $this->mapper->plain($category->getName()),
                    'url' => (string) $category->getUrl(),
                ];
            }
        }
        return $this->format->render(
            $base,
            $this->mapper->plain($name !== '' ? $name : $store->getFrontendName()),
            $this->mapper->plain($description),
            [(string) __('Pages') => $pages, (string) __('Product categories') => $links]
        );
    }

    /**
     * Why we can't serve llms.txt for a store view.
     *
     * Code to a plain-language reason; empty when we can.
     *
     * @param StoreInterface $store Store view.
     * @param bool $withLiveCheck Include the last read of /llms.txt over HTTP.
     * @return array
     */
    public function conflicts(StoreInterface $store, bool $withLiveCheck = true): array
    {
        $found = [];
        $storeId = (int) $store->getId();
        $base = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        if (!preg_match('#^https?://[^/]+/?$#i', $base)) {
            $found['subfolder'] = (string) __(
                'This store view isn’t at the root of its domain (%1), and llms.txt only works there '
                . '(for example example.com/llms.txt).',
                $base
            );
        }
        foreach ([DirectoryList::PUB, DirectoryList::ROOT] as $dir) {
            if ($this->file->isExists($this->directories->getPath($dir) . '/llms.txt')) {
                $found['file'] = (string) __(
                    'An llms.txt file already exists in your site’s folder (pub/llms.txt). We never replace it. '
                    . 'If you want us to serve llms.txt instead, delete or rename that file first.'
                );
                break;
            }
        }
        $module = $this->knownModules->serving($storeId);
        if ($module !== '') {
            $found['module'] = (string) __(
                '%1 already serves llms.txt (its llms.txt setting is on). Keep theirs, '
                . 'or turn it off in that module first; two modules can’t answer the same address.',
                $module
            );
        }
        if ($this->hasRewrite($storeId)) {
            $found['url_rewrite'] = (string) __(
                'A URL rewrite for llms.txt exists for this store view (Marketing › SEO & Search › URL Rewrites). '
                . 'Delete it first if you want us to serve llms.txt.'
            );
        }
        $check = $this->lastCheck($storeId);
        if ($withLiveCheck && $found === [] && $check['result'] === 'elsewhere') {
            $found['served'] = (string) __(
                'Your site already answers at /llms.txt (%1): another module, your theme or your server. '
                . 'We stop so we don’t replace it. Open it to see what it is; if it shouldn’t be there, '
                . 'remove it and check again.',
                $this->found($check)
            );
        }
        return $found;
    }

    /**
     * Whether a URL rewrite claims llms.txt in a store view.
     *
     * @param int $storeId Store view.
     * @return bool
     */
    private function hasRewrite(int $storeId): bool
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('url_rewrite');
        if (!$db->isTableExists($table)) {
            return false;
        }
        $targets = $db->fetchCol(
            $db->select()->from($table, ['target_path'])
                ->where('request_path IN (?)', ['llms.txt', '/llms.txt'])
                ->where('store_id = ?', $storeId)
        );
        foreach ($targets as $target) {
            // A known module's own rewrite: its llms.txt setting decides (the module check).
            if (!$this->knownModules->ownsRewrite((string) $target)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reads /llms.txt over HTTP and remembers what answered:
     * none (nothing there), ours (our header), elsewhere (someone else serves it), any_page (a
     * 200 web page, but a made-up address gets the same, so a theme answering every missing
     * address) or unknown (the read failed). With the status, content type and first line.
     *
     * @param StoreInterface $store Store view.
     * @return array
     */
    public function checkNow(StoreInterface $store): array
    {
        $base = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        $response = $this->fetch(rtrim($base, '/') . '/llms.txt');
        $check = ['result' => 'unknown', 'at' => time(), 'code' => 0, 'type' => '', 'start' => '', 'url' => ''];
        if ($response !== null) {
            $body = trim($response['body']);
            $first = trim((string) preg_replace('/\s+/u', ' ', (string) strtok($body, "\n")));
            $check = array_merge($check, [
                'code' => $response['code'],
                'type' => $response['type'],
                'start' => mb_substr($first, 0, 80),
                'url' => rtrim($base, '/') . '/llms.txt',
            ]);
            if ($response['ours']) {
                $check['result'] = 'ours';
            } elseif ($response['code'] !== 200 || $body === '') {
                $check['result'] = 'none';
            } elseif ($response['type'] === 'text/html' && $this->answersAnyAddress($base)) {
                $check['result'] = 'any_page';
            } else {
                $check['result'] = 'elsewhere';
            }
        }
        $all = $this->flags->getFlagData(self::CHECK_FLAG);
        $all = is_array($all) ? $all : [];
        $all[(string) $store->getId()] = $check;
        $this->flags->saveFlag(self::CHECK_FLAG, $all);
        return $check;
    }

    /**
     * The last read of /llms.txt for a store view.
     *
     * @param int $storeId Store view.
     * @return array
     */
    public function lastCheck(int $storeId): array
    {
        $all = $this->flags->getFlagData(self::CHECK_FLAG);
        $check = is_array($all) && isset($all[(string) $storeId]) ? (array) $all[(string) $storeId] : [];
        return array_merge(
            ['result' => 'unknown', 'at' => 0, 'code' => 0, 'type' => '', 'start' => '', 'url' => ''],
            $check
        );
    }

    /**
     * What a read found, in words: "HTTP 200, text/plain, starting “# Store”".
     *
     * @param array $check The read.
     * @return string
     */
    public function found(array $check): string
    {
        $parts = ['HTTP ' . (int) $check['code']];
        if ((string) $check['type'] !== '') {
            $parts[] = (string) $check['type'];
        }
        if ((string) $check['start'] !== '') {
            $parts[] = (string) __('starting “%1”', (string) $check['start']);
        }
        return implode(', ', $parts);
    }

    /**
     * Whether the site answers 200 with a web page for an address that can't exist.
     *
     * @param string $base Store view's base address.
     * @return bool
     */
    private function answersAnyAddress(string $base): bool
    {
        $path = 'chooza-arc-missing-' . $this->random->getRandomString(12, Random::CHARS_LOWERS . Random::CHARS_DIGITS);
        $response = $this->fetch(rtrim($base, '/') . '/' . $path . '.txt');
        return $response !== null && $response['code'] === 200 && $response['type'] === 'text/html';
    }

    /**
     * One read without following redirects: code, content type, body, whether it is ours.
     *
     * @param string $url Address on this site.
     * @return array|null Null when the read failed.
     */
    private function fetch(string $url): ?array
    {
        $client = $this->curlFactory->create();
        $client->setTimeout(8);
        $client->addHeader('Cache-Control', 'no-cache');
        try {
            $client->get($url);
        } catch (\Throwable $error) {
            return null;
        }
        $code = (int) $client->getStatus();
        if ($code === 0) {
            return null;
        }
        $headers = array_change_key_case((array) $client->getHeaders(), CASE_LOWER);
        $type = $headers['content-type'] ?? '';
        $type = strtolower(trim(explode(';', is_array($type) ? (string) reset($type) : (string) $type)[0]));
        return [
            'code' => $code,
            'type' => $type,
            'body' => (string) $client->getBody(),
            'ours' => isset($headers[strtolower(self::HEADER)]),
        ];
    }
}
