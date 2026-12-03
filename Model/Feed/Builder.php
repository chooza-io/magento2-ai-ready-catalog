<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Feed;

use Chooza\AiReadyCatalog\Model\Config;
use Chooza\AiReadyCatalog\Model\Product\MapperFactory;
use Chooza\AiReadyCatalog\Model\Product\Source;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\FlagManager;
use Magento\Framework\Math\Random;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The OpenAI product feed, one JSONL file per store view, rebuilt in the background.
 *
 * The file is written to var/chooza_arc/ (not reachable from the web; the admin can
 * download it). Only if the merchant turns on "Feed address" is a copy put under
 * pub/media/chooza_arc/<random token>/, so it can be given to OpenAI as a hosted URL. We
 * never submit anything to OpenAI.
 */
class Builder
{
    public const STATUS_FLAG = 'chooza_arc_feed';
    /** Random public folder names, by store view id. */
    public const TOKEN_FLAG = 'chooza_arc_feed_token';
    public const DIR = 'chooza_arc';
    private const BATCH = 100;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Source
     */
    private $products;

    /**
     * @var MapperFactory
     */
    private $mapperFactory;

    /**
     * @var RowBuilder
     */
    private $rows;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var Random
     */
    private $random;

    /**
     * @param Config $config The module's settings.
     * @param ScopeConfigInterface $scopeConfig Magento's configuration.
     * @param Source $products Products.
     * @param MapperFactory $mapperFactory Product mappers.
     * @param RowBuilder $rows Feed rows.
     * @param Filesystem $filesystem Files.
     * @param FlagManager $flags Saved status.
     * @param StoreManagerInterface $storeManager Store views.
     * @param Json $json JSON.
     * @param Random $random Random token.
     */
    public function __construct(
        Config $config,
        ScopeConfigInterface $scopeConfig,
        Source $products,
        MapperFactory $mapperFactory,
        RowBuilder $rows,
        Filesystem $filesystem,
        FlagManager $flags,
        StoreManagerInterface $storeManager,
        Json $json,
        Random $random
    ) {
        $this->config = $config;
        $this->scopeConfig = $scopeConfig;
        $this->products = $products;
        $this->mapperFactory = $mapperFactory;
        $this->rows = $rows;
        $this->filesystem = $filesystem;
        $this->flags = $flags;
        $this->storeManager = $storeManager;
        $this->json = $json;
        $this->random = $random;
    }

    /**
     * Rebuilds every active store view's feed.
     *
     * @return array Store view id to its status.
     */
    public function buildAll(): array
    {
        $out = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ($store->getIsActive()) {
                $out[(int) $store->getId()] = $this->build($store);
            }
        }
        return $out;
    }

    /**
     * The settings a store view's rows are built with.
     *
     * Magento's own values fill the fields the merchant left empty.
     *
     * @param StoreInterface $store Store view.
     * @return array
     */
    public function settings(StoreInterface $store): array
    {
        $storeId = (int) $store->getId();
        $settings = $this->config->feed($storeId);
        if ($settings['seller_name'] === '') {
            $name = (string) $this->scopeConfig->getValue(
                'general/store_information/name',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
            $settings['seller_name'] = trim($name !== '' ? $name : (string) $store->getFrontendName());
        }
        if ($settings['seller_url'] === '') {
            $settings['seller_url'] = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        }
        if ($settings['store_country'] === '') {
            $settings['store_country'] = strtoupper((string) $this->scopeConfig->getValue(
                'general/country/default',
                ScopeInterface::SCOPE_STORE,
                $storeId
            ));
        }
        return $settings;
    }

    /**
     * Builds one store view's feed and saves its status.
     *
     * @param StoreInterface $store Store view.
     * @return array rows, excluded, reasons (code to count), warnings, products (looked at),
     *               products_ready (with at least one row in the feed), built_at, file, url.
     */
    public function build(StoreInterface $store): array
    {
        $storeId = (int) $store->getId();
        $settings = $this->settings($store);
        $var = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $file = self::DIR . '/' . $this->fileName($store);
        $temp = $file . '.tmp';
        $var->create(self::DIR);
        $stream = $var->openFile($temp, 'w');
        $status = [
            'rows' => 0,
            'excluded' => 0,
            'reasons' => [],
            'warnings' => 0,
            'products' => 0,
            'products_ready' => 0,
        ];
        $mapper = $this->mapperFactory->create();
        $after = 0;
        try {
            do {
                $batch = $this->products->parents($storeId, $after, self::BATCH);
                foreach ($batch as $product) {
                    $after = (int) $product->getId();
                    $rowsBefore = $status['rows'];
                    $entries = 0;
                    foreach ($mapper->map($product, $store) as $entry) {
                        ++$entries;
                        $this->addRow($stream, $status, $entry, $settings);
                    }
                    // Feed-ready: a product with at least one row (itself or a variation) in the feed.
                    if ($entries > 0) {
                        ++$status['products'];
                        $status['products_ready'] += $status['rows'] > $rowsBefore ? 1 : 0;
                    }
                }
            } while (count($batch) === self::BATCH);
        } finally {
            $stream->close();
        }
        $var->renameFile($temp, $file);
        arsort($status['reasons']);
        $status['built_at'] = time();
        $status['file'] = $file;
        $status['url'] = '';
        $all = $this->flags->getFlagData(self::STATUS_FLAG);
        $all = is_array($all) ? $all : [];
        $all[(string) $storeId] = $status;
        $this->flags->saveFlag(self::STATUS_FLAG, $all);
        $status['url'] = $this->publish($store);
        return $status;
    }

    /**
     * Writes one item's row, or counts why it is left out.
     *
     * @param \Magento\Framework\Filesystem\File\WriteInterface $stream The feed file.
     * @param array $status Counts so far.
     * @param array $entry The mapped item and its extra fields.
     * @param array $settings Feed settings.
     * @return void
     */
    private function addRow($stream, array &$status, array $entry, array $settings): void
    {
        $result = $this->rows->build($entry['item'], $entry['extra'], $settings);
        $status['warnings'] += count($result['warnings']);
        if ($result['row'] === null) {
            ++$status['excluded'];
            foreach ($result['reasons'] as $reason) {
                $status['reasons'][$reason] = ($status['reasons'][$reason] ?? 0) + 1;
            }
            return;
        }
        $stream->write($this->json->serialize($result['row']) . "\n");
        ++$status['rows'];
    }

    /**
     * Puts a store view's public copy in place (feed address on) or removes it (off), and
     * removes every copy no live store view owns. Called after each build, after the settings
     * are saved and after Regenerate, so turning the address off takes effect at once.
     *
     * Each store view has its own random folder, made when its address is turned on and
     * forgotten when it is turned off: turning it back on gives a new address. The folders
     * hold an empty index.html, so a server that lists folders shows nothing.
     *
     * @param StoreInterface $store Store view.
     * @return string The public address, or '' when off.
     */
    public function publish(StoreInterface $store): string
    {
        $storeId = (int) $store->getId();
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $url = '';
        if ($this->isPublic($store)) {
            $folder = self::DIR . '/' . $this->token($storeId);
            $target = $folder . '/' . $this->fileName($store);
            $media->create($folder);
            foreach ([self::DIR, $folder] as $dir) {
                if (!$media->isExist($dir . '/index.html')) {
                    $media->writeFile($dir . '/index.html', '');
                }
            }
            $var = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
            $source = self::DIR . '/' . $this->fileName($store);
            if ($var->isExist($source)) {
                $var->copyFile($source, $target, $media);
                $url = rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/') . '/' . $target;
            }
        } else {
            $tokens = $this->tokens();
            if (isset($tokens[(string) $storeId])) {
                unset($tokens[(string) $storeId]);
                $this->flags->saveFlag(self::TOKEN_FLAG, $tokens);
            }
        }
        $this->prune();
        $this->saveUrl($storeId, $url);
        return $url;
    }

    /**
     * Publishes every store view again (after the settings are saved).
     *
     * @return void
     */
    public function publishAll(): void
    {
        foreach ($this->storeManager->getStores(false) as $store) {
            $this->publish($store);
        }
    }

    /**
     * "New feed address": a new random folder for a store view; the old address stops working.
     *
     * @param StoreInterface $store Store view.
     * @return string The new address, or '' when the feed address is off.
     */
    public function regenerate(StoreInterface $store): string
    {
        $tokens = $this->tokens();
        unset($tokens[(string) $store->getId()]);
        $this->flags->saveFlag(self::TOKEN_FLAG, $tokens);
        return $this->publish($store);
    }

    /**
     * Whether a store view's feed address is on (and the store view is live).
     *
     * @param StoreInterface $store Store view.
     * @return bool
     */
    private function isPublic(StoreInterface $store): bool
    {
        return $store->getIsActive() && $this->config->feed((int) $store->getId())['public_url'];
    }

    /**
     * Deletes every public copy that isn't a live store view's current one.
     *
     * That is folders of a forgotten address or of a deleted or turned-off store view, and
     * other files in a live folder.
     *
     * @return void
     */
    private function prune(): void
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        if (!$media->isExist(self::DIR)) {
            return;
        }
        $tokens = $this->tokens();
        $keep = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            $token = $tokens[(string) $store->getId()] ?? '';
            if ($token !== '' && $this->isPublic($store)) {
                $keep[$token] = $this->fileName($store);
            }
        }
        foreach ($media->read(self::DIR) as $path) {
            $name = $this->lastPart($path);
            if ($name === 'index.html') {
                continue;
            }
            if (!isset($keep[$name]) || !$media->isDirectory($path)) {
                $media->delete($path);
                continue;
            }
            foreach ($media->read($path) as $inner) {
                if (!in_array($this->lastPart($inner), ['index.html', $keep[$name]], true)) {
                    $media->delete($inner);
                }
            }
        }
    }

    /**
     * The last part of a relative path.
     *
     * @param string $path The path.
     * @return string
     */
    private function lastPart(string $path): string
    {
        $slash = strrpos($path, '/');
        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * A store view's feed file name.
     *
     * @param StoreInterface $store Store view.
     * @return string
     */
    private function fileName(StoreInterface $store): string
    {
        return 'feed-' . $store->getCode() . '.jsonl';
    }

    /**
     * The random folder names, by store view id.
     *
     * @return array<string, string>
     */
    private function tokens(): array
    {
        $tokens = $this->flags->getFlagData(self::TOKEN_FLAG);
        return is_array($tokens) ? array_filter(
            $tokens,
            static fn ($token): bool => is_string($token) && preg_match('/^[a-z0-9]{32}$/', $token) === 1
        ) : [];
    }

    /**
     * A store view's random folder name (made when first needed).
     *
     * @param int $storeId Store view.
     * @return string
     */
    private function token(int $storeId): string
    {
        $tokens = $this->tokens();
        if (!isset($tokens[(string) $storeId])) {
            $tokens[(string) $storeId] = $this->random->getRandomString(
                32,
                Random::CHARS_LOWERS . Random::CHARS_DIGITS
            );
            $this->flags->saveFlag(self::TOKEN_FLAG, $tokens);
        }
        return $tokens[(string) $storeId];
    }

    /**
     * Saves the address shown on the Product feed screen.
     *
     * @param int $storeId Store view.
     * @param string $url The address, or ''.
     * @return void
     */
    private function saveUrl(int $storeId, string $url): void
    {
        $all = $this->flags->getFlagData(self::STATUS_FLAG);
        if (!is_array($all) || !isset($all[(string) $storeId])) {
            return;
        }
        $all[(string) $storeId]['url'] = $url;
        $this->flags->saveFlag(self::STATUS_FLAG, $all);
    }

    /**
     * The saved status of a store view's feed (empty before the first build).
     *
     * @param int $storeId Store view.
     * @return array
     */
    public function status(int $storeId): array
    {
        $all = $this->flags->getFlagData(self::STATUS_FLAG);
        return is_array($all) && isset($all[(string) $storeId]) ? (array) $all[(string) $storeId] : [];
    }
}
