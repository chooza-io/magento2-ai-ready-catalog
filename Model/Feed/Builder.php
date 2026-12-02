<?php
/**
 * AI-Ready Catalog by Chooza.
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
     * @return array rows, excluded, reasons (code to count), warnings, built_at, file, url.
     */
    public function build(StoreInterface $store): array
    {
        $storeId = (int) $store->getId();
        $settings = $this->settings($store);
        $var = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $file = self::DIR . '/feed-' . $store->getCode() . '.jsonl';
        $temp = $file . '.tmp';
        $var->create(self::DIR);
        $stream = $var->openFile($temp, 'w');
        $status = ['rows' => 0, 'excluded' => 0, 'reasons' => [], 'warnings' => 0];
        $mapper = $this->mapperFactory->create();
        $after = 0;
        try {
            do {
                $batch = $this->products->parents($storeId, $after, self::BATCH);
                foreach ($batch as $product) {
                    $after = (int) $product->getId();
                    foreach ($mapper->map($product, $store) as $entry) {
                        $this->addRow($stream, $status, $entry, $settings);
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
        $status['url'] = $this->publish($store, $file, $settings['public_url']);
        $all = $this->flags->getFlagData(self::STATUS_FLAG);
        $all = is_array($all) ? $all : [];
        $all[(string) $storeId] = $status;
        $this->flags->saveFlag(self::STATUS_FLAG, $all);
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
     * Copies the feed to the public address, or removes the copy.
     *
     * The copy exists only while the merchant has the feed address turned on.
     *
     * @param StoreInterface $store Store view.
     * @param string $file Path in var/.
     * @param bool $public Whether the feed address is on.
     * @return string The public address, or '' when off.
     */
    private function publish(StoreInterface $store, string $file, bool $public): string
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $target = self::DIR . '/' . $this->token() . '/feed-' . $store->getCode() . '.jsonl';
        if (!$public) {
            if ($media->isExist($target)) {
                $media->delete($target);
            }
            return '';
        }
        $var = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $var->copyFile($file, $target, $media);
        return rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/') . '/' . $target;
    }

    /**
     * The random part of the public feed address (made once).
     *
     * @return string
     */
    public function token(): string
    {
        $token = (string) $this->flags->getFlagData(self::TOKEN_FLAG);
        if (!preg_match('/^[a-z0-9]{32}$/', $token)) {
            $token = $this->random->getRandomString(32, Random::CHARS_LOWERS . Random::CHARS_DIGITS);
            $this->flags->saveFlag(self::TOKEN_FLAG, $token);
        }
        return $token;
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
