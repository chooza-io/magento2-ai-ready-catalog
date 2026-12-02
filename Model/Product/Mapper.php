<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Product;

use Chooza\AiReadyCatalog\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as AttributeCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads a Magento product into the shared product shape the catalog-quality rules judge,
 * for one store view: one item per simple product, one per child of a configurable one.
 *
 * A key that is left out means "we couldn't read this" (the rule says unknown); null or ''
 * means "read, and empty". Where brand, GTIN or MPN come from is counted, so the report
 * can show it, and the merchant can pick another attribute in the settings.
 */
class Mapper
{
    /**
     * Attributes brand, GTIN and MPN are read from when no attribute is chosen, in order.
     * Magento has no core GTIN or brand field; these are the attribute codes stores use most.
     */
    public const AUTO_SOURCES = [
        'brand' => ['brand', 'manufacturer'],
        'gtin' => ['gtin', 'ean', 'upc', 'isbn', 'barcode'],
        'mpn' => ['mpn'],
    ];
    /** Attributes the product data itself is read from: not listed as extra attributes. */
    private const OWN_FIELDS = [
        'name', 'description', 'short_description', 'price', 'special_price', 'special_from_date',
        'special_to_date', 'cost', 'weight', 'status', 'visibility', 'url_key', 'image', 'small_image',
        'thumbnail', 'swatch_image', 'media_gallery', 'tax_class_id', 'gift_message_available',
        'quantity_and_stock_status',
        'meta_title', 'meta_keyword', 'meta_description', 'news_from_date', 'news_to_date', 'custom_design',
        'custom_layout', 'page_layout', 'options_container', 'country_of_manufacture', 'msrp',
        'msrp_display_actual_price_type', 'url_path', 'category_ids', 'tier_price', 'sku', 'has_options',
        'required_options', 'length', 'width', 'height', 'ts_dimensions_length', 'ts_dimensions_width',
        'ts_dimensions_height',
    ];
    private const DIMENSIONS = [
        'length' => ['length', 'ts_dimensions_length'],
        'width' => ['width', 'ts_dimensions_width'],
        'height' => ['height', 'ts_dimensions_height'],
    ];

    /**
     * @var Config
     */
    private $config;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var StockRegistryInterface
     */
    private $stockRegistry;

    /**
     * @var Configurable
     */
    private $configurable;

    /**
     * @var CategoryCollectionFactory
     */
    private $categoryCollectionFactory;

    /**
     * @var AttributeCollectionFactory
     */
    private $attributeCollectionFactory;

    /**
     * Per store view: category id to name, path and level.
     *
     * @var array
     */
    private $categories = [];

    /**
     * Product attributes shown on the storefront: code to label.
     *
     * @var array|null
     */
    private $extraAttributes;

    /**
     * Per field: source label to how many items it was read from.
     *
     * @var array
     */
    private $sources = [];

    /**
     * @param Config $config The module's settings.
     * @param ScopeConfigInterface $scopeConfig Magento's configuration.
     * @param StockRegistryInterface $stockRegistry Stock.
     * @param Configurable $configurable Configurable products.
     * @param CategoryCollectionFactory $categoryCollectionFactory Categories.
     * @param AttributeCollectionFactory $attributeCollectionFactory Product attributes.
     */
    public function __construct(
        Config $config,
        ScopeConfigInterface $scopeConfig,
        StockRegistryInterface $stockRegistry,
        Configurable $configurable,
        CategoryCollectionFactory $categoryCollectionFactory,
        AttributeCollectionFactory $attributeCollectionFactory
    ) {
        $this->config = $config;
        $this->scopeConfig = $scopeConfig;
        $this->stockRegistry = $stockRegistry;
        $this->configurable = $configurable;
        $this->categoryCollectionFactory = $categoryCollectionFactory;
        $this->attributeCollectionFactory = $attributeCollectionFactory;
    }

    /**
     * Items of one parent product in a store view: the product, or each enabled child.
     *
     * @param Product $product A product loaded for the store view (not a child-only product).
     * @param StoreInterface $store The store view.
     * @return array List of ['item' => shared shape, 'extra' => feed-only fields].
     */
    public function map(Product $product, StoreInterface $store): array
    {
        $storeId = (int) $store->getId();
        $base = $this->parentFields($product, $store);
        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            $entries = [];
            $options = $this->configurableOptions($product);
            $children = $this->configurable->getUsedProductCollection($product);
            // Out-of-stock variations included too (see Source::base()).
            $children->setFlag('has_stock_status_filter', true);
            $children->addAttributeToSelect('*')
                ->addStoreFilter($storeId)
                ->setStoreId($storeId)
                ->addAttributeToFilter('status', Product\Attribute\Source\Status::STATUS_ENABLED);
            foreach ($children as $child) {
                $entries[] = $this->variationEntry($product, $child, $store, $base, $options);
            }
            if ($entries !== []) {
                return $entries;
            }
        }
        return [$this->simpleEntry($product, $store, $base)];
    }

    /**
     * Source counts collected since the mapper was created.
     *
     * @return array
     */
    public function sources(): array
    {
        return $this->sources;
    }

    /**
     * Fields a product shares with its children.
     *
     * @param Product $product Parent product.
     * @param StoreInterface $store Store view.
     * @return array
     */
    private function parentFields(Product $product, StoreInterface $store): array
    {
        $category = $this->category($product, $store);
        $gallery = [];
        $main = $this->imageUrl((string) $product->getData('image'), $store);
        // A collection (Traversable): (array) would list its properties, not its images.
        $images = $product->getMediaGalleryImages();
        foreach (is_iterable($images) ? $images : [] as $image) {
            $url = is_object($image) ? (string) $image->getData('url') : '';
            if ($url !== '' && $url !== $main && !(is_object($image) && $image->getData('disabled'))) {
                $gallery[] = $url;
            }
        }
        $locale = (string) $this->scopeConfig->getValue(
            DirectoryHelper::XML_PATH_DEFAULT_LOCALE,
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        );
        return [
            'language' => strtolower((string) strtok($locale !== '' ? $locale : 'en_US', '_')),
            'url' => (string) $product->getProductUrl(),
            'title' => $this->plain($product->getName()),
            'description' => $this->plain($product->getData('description')),
            'shortDescription' => $this->plain($product->getData('short_description')),
            'imageUrl' => $main,
            'gallery' => $gallery,
            'category' => $category['name'],
            'categoryPath' => $category['path'],
            'attributes' => $this->attributes($product, []),
        ];
    }

    /**
     * A product without children.
     *
     * @param Product $product Product.
     * @param StoreInterface $store Store view.
     * @param array $base From parentFields().
     * @return array
     */
    private function simpleEntry(Product $product, StoreInterface $store, array $base): array
    {
        $item = [
            'id' => (string) $product->getId(),
            'kind' => 'simple',
            'language' => $base['language'],
            'url' => $base['url'],
            'title' => $base['title'],
            'description' => $base['description'],
            'shortDescription' => $base['shortDescription'],
            'price' => $this->amount($product->getFinalPrice()),
            'currency' => (string) $store->getBaseCurrencyCode(),
            'availability' => $this->availability($product, (int) $store->getWebsiteId()),
            'imageUrl' => $base['imageUrl'],
            'additionalImageUrls' => $base['gallery'],
            'brand' => $this->read('brand', $product, null, (int) $store->getId()),
            'gtin' => $this->read('gtin', $product, null, (int) $store->getId()),
            'mpn' => $this->read('mpn', $product, null, (int) $store->getId()),
            'category' => $base['category'],
            'attributes' => $base['attributes'],
            'physical' => $this->isPhysical($product),
            'weight' => $this->amount($product->getData('weight')),
        ];
        return $this->finish($item + $this->dimensions($product, null), $product, $store, $base);
    }

    /**
     * One child of a configurable product.
     *
     * @param Product $parent Parent product.
     * @param Product $child Child product.
     * @param StoreInterface $store Store view.
     * @param array $base From parentFields().
     * @param array $options Configurable attribute code to label.
     * @return array
     */
    private function variationEntry(
        Product $parent,
        Product $child,
        StoreInterface $store,
        array $base,
        array $options
    ): array {
        $storeId = (int) $store->getId();
        $description = $this->plain($child->getData('description'));
        $image = $this->imageUrl((string) $child->getData('image'), $store);
        $values = [];
        foreach (array_keys($options) as $code) {
            $text = $child->getAttributeText($code);
            $text = is_array($text) ? implode(', ', $text) : (string) $text;
            $values[mb_substr($code, 0, 100)] = trim($text) !== '' ? mb_substr(trim($text), 0, 200) : null;
        }
        $item = [
            'id' => (string) $child->getId(),
            'kind' => 'variation',
            'groupId' => (string) $parent->getId(),
            'language' => $base['language'],
            'url' => $base['url'],
            'title' => $this->plain($child->getName()) !== '' ? $this->plain($child->getName()) : $base['title'],
            'description' => $description !== '' ? $description : $base['description'],
            'shortDescription' => $base['shortDescription'],
            'price' => $this->amount($child->getFinalPrice()),
            'currency' => (string) $store->getBaseCurrencyCode(),
            'availability' => $this->availability($child, (int) $store->getWebsiteId()),
            'imageUrl' => $image ?? $base['imageUrl'],
            'additionalImageUrls' => $base['gallery'],
            'brand' => $this->read('brand', $child, $parent, $storeId),
            'gtin' => $this->read('gtin', $child, $parent, $storeId),
            'mpn' => $this->read('mpn', $child, $parent, $storeId),
            'category' => $base['category'],
            'attributes' => $this->attributes($parent, $options),
            'variationAttributes' => $values,
            'physical' => $this->isPhysical($child),
            'weight' => $this->amount($child->getData('weight') ?? $parent->getData('weight')),
        ];
        return $this->finish($item + $this->dimensions($child, $parent), $child, $store, $base);
    }

    /**
     * Adds what the OpenAI feed needs beyond the rules.
     *
     * @param array $item Item.
     * @param Product $product The product or child.
     * @param StoreInterface $store Store view.
     * @param array $base From parentFields().
     * @return array
     */
    private function finish(array $item, Product $product, StoreInterface $store, array $base): array
    {
        $regular = $this->amount($product->getPrice());
        $final = $this->amount($product->getFinalPrice());
        $weightUnit = (string) $this->scopeConfig->getValue(
            DirectoryHelper::XML_PATH_WEIGHT_UNIT,
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        );
        return [
            'item' => $item,
            'extra' => [
                'parentId' => (int) ($item['groupId'] ?? $item['id']),
                'sku' => (string) $product->getSku(),
                'regularPrice' => $regular,
                'salePrice' => $final !== null && $regular !== null && (float) $final < (float) $regular
                    ? $final
                    : null,
                'categoryPath' => $base['categoryPath'],
                'weightUnit' => $weightUnit !== '' ? $weightUnit : 'lbs',
                // Magento's dimension attributes follow its weight unit: inches with pounds.
                'dimensionUnit' => $weightUnit === 'kgs' ? 'cm' : 'in',
            ],
        ];
    }

    /**
     * Brand, GTIN or MPN: the chosen attribute, or the first usual one with a value.
     *
     * A child's own value wins over its parent's.
     *
     * @param string $field brand, gtin or mpn.
     * @param Product $product Product or child.
     * @param Product|null $parent Parent of a child.
     * @param int $storeId Store view.
     * @return string|null Null when no attribute has a value.
     */
    private function read(string $field, Product $product, ?Product $parent, int $storeId): ?string
    {
        $mapped = $this->config->mapping($field, $storeId);
        $codes = $mapped !== '' ? [$mapped] : self::AUTO_SOURCES[$field];
        foreach ($codes as $code) {
            foreach (array_filter([$product, $parent]) as $candidate) {
                $value = $this->attributeValue($candidate, $code);
                if ($value !== null) {
                    $this->count(
                        $field,
                        ($mapped !== '' ? 'Your chosen attribute "' : 'Attribute "') . $code . '"'
                    );
                    return $value;
                }
            }
        }
        $this->count($field, '');
        return null;
    }

    /**
     * An attribute's storefront text (option labels for select attributes), or null.
     *
     * @param Product $product Product.
     * @param string $code Attribute code.
     * @return string|null
     */
    private function attributeValue(Product $product, string $code): ?string
    {
        $raw = $product->getData($code);
        if ($raw === null || $raw === '' || $raw === false) {
            return null;
        }
        $resource = $product->getResource();
        $attribute = $resource ? $resource->getAttribute($code) : false;
        if ($attribute && $attribute->usesSource()) {
            $text = $product->getAttributeText($code);
            $raw = is_array($text) ? implode(', ', $text) : $text;
        }
        return $this->text($raw);
    }

    /**
     * Counts which source a field came from ('' = none).
     *
     * @param string $field Field.
     * @param string $label Source label.
     * @return void
     */
    private function count(string $field, string $label): void
    {
        $this->sources[$field][$label] = ($this->sources[$field][$label] ?? 0) + 1;
    }

    /**
     * The storefront attributes with a value, code to text ("color" => "Red").
     *
     * @param Product $product Product.
     * @param array $skip Attribute codes to leave out (a configurable product's options).
     * @return array
     */
    private function attributes(Product $product, array $skip): array
    {
        $out = [];
        foreach ($this->extraAttributes() as $code => $label) {
            if (isset($skip[$code])) {
                continue;
            }
            $value = $this->attributeValue($product, $code);
            if ($value === null || in_array($value, ['No', 'N/A'], true)) {
                continue;
            }
            $out[mb_substr($code, 0, 100)] = mb_substr($value, 0, 1000);
        }
        return $out;
    }

    /**
     * Product attributes shown on the storefront or used for layered navigation.
     *
     * The fields read on their own are left out.
     *
     * @return array Code to label.
     */
    private function extraAttributes(): array
    {
        if ($this->extraAttributes === null) {
            $this->extraAttributes = [];
            $collection = $this->attributeCollectionFactory->create()
                ->addFieldToFilter(
                    ['is_visible_on_front', 'is_filterable'],
                    [['eq' => 1], ['gt' => 0]]
                );
            // Brand, GTIN and MPN are identifiers, read on their own: not descriptive attributes.
            $identifiers = array_merge(...array_values(self::AUTO_SOURCES));
            foreach ($collection as $attribute) {
                $code = (string) $attribute->getAttributeCode();
                if (!in_array($code, self::OWN_FIELDS, true) && !in_array($code, $identifiers, true)) {
                    $this->extraAttributes[$code] = (string) $attribute->getFrontendLabel();
                }
            }
        }
        return $this->extraAttributes;
    }

    /**
     * A configurable product's option attributes: code to label.
     *
     * @param Product $product Configurable product.
     * @return array
     */
    private function configurableOptions(Product $product): array
    {
        $out = [];
        foreach ($this->configurable->getConfigurableAttributesAsArray($product) as $attribute) {
            if (isset($attribute['attribute_code'])) {
                $code = (string) $attribute['attribute_code'];
                $out[$code] = (string) ($attribute['label'] ?? $code);
            }
        }
        return $out;
    }

    /**
     * Length, width and height, when the store has such attributes; left out otherwise.
     *
     * @param Product $product Product or child.
     * @param Product|null $parent Parent of a child.
     * @return array
     */
    private function dimensions(Product $product, ?Product $parent): array
    {
        $out = [];
        $resource = $product->getResource();
        foreach (self::DIMENSIONS as $axis => $codes) {
            foreach ($codes as $code) {
                if ($resource && $resource->getAttribute($code)) {
                    $value = $product->getData($code);
                    if (($value === null || $value === '') && $parent !== null) {
                        $value = $parent->getData($code);
                    }
                    $out[$axis] = $this->amount($value);
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Stock status in the spec's words.
     *
     * @param Product $product Product or child.
     * @param int $websiteId Website.
     * @return string|null
     */
    private function availability(Product $product, int $websiteId): ?string
    {
        $stock = $this->stockRegistry->getStockItem((int) $product->getId(), $websiteId);
        if (!$stock->getItemId()) {
            return null;
        }
        if ($stock->getIsInStock() && (!$stock->getManageStock() || (float) $stock->getQty() > 0)) {
            return 'in_stock';
        }
        if ($stock->getIsInStock() && (int) $stock->getBackorders() > 0) {
            return 'backorder';
        }
        return $stock->getIsInStock() ? 'in_stock' : 'out_of_stock';
    }

    /**
     * Whether a product is shipped (not virtual or downloadable).
     *
     * @param Product $product Product.
     * @return bool
     */
    private function isPhysical(Product $product): bool
    {
        return !in_array($product->getTypeId(), ['virtual', 'downloadable', 'giftcard'], true)
            || (bool) $product->getData('giftcard_type');
    }

    /**
     * The product's most specific category in this store view, and its path ("Men > Tops").
     *
     * @param Product $product Product.
     * @param StoreInterface $store Store view.
     * @return array name and path (null when there is none).
     */
    private function category(Product $product, StoreInterface $store): array
    {
        $categories = $this->categories((int) $store->getId(), (int) $store->getRootCategoryId());
        $best = null;
        foreach ((array) $product->getCategoryIds() as $id) {
            $category = $categories[(int) $id] ?? null;
            if ($category !== null && ($best === null || $category['level'] > $best['level'])) {
                $best = $category;
            }
        }
        if ($best === null) {
            return ['name' => null, 'path' => null];
        }
        $names = [];
        foreach ($best['path'] as $id) {
            if (isset($categories[$id])) {
                $names[] = $categories[$id]['name'];
            }
        }
        return ['name' => $best['name'], 'path' => implode(' > ', $names)];
    }

    /**
     * A store view's categories below its root: id to name, ancestor ids and level.
     *
     * @param int $storeId Store view.
     * @param int $rootId The store's root category.
     * @return array
     */
    private function categories(int $storeId, int $rootId): array
    {
        if (!isset($this->categories[$storeId])) {
            $this->categories[$storeId] = [];
            $collection = $this->categoryCollectionFactory->create()
                ->setStoreId($storeId)
                ->addAttributeToSelect('name')
                ->addPathsFilter('1/' . $rootId . '/');
            foreach ($collection as $category) {
                $path = array_map('intval', explode('/', (string) $category->getPath()));
                // Below the store's root: drop "1" and the root itself.
                $path = array_values(array_slice($path, 2));
                $this->categories[$storeId][(int) $category->getId()] = [
                    'name' => $this->plain($category->getName()),
                    'path' => $path,
                    'level' => (int) $category->getLevel(),
                ];
            }
        }
        return $this->categories[$storeId];
    }

    /**
     * Full image address in the store view, or null for no image.
     *
     * @param string $file Image file ("/m/b/mb01-blue-0.jpg").
     * @param StoreInterface $store Store view.
     * @return string|null
     */
    private function imageUrl(string $file, StoreInterface $store): ?string
    {
        if ($file === '' || $file === 'no_selection') {
            return null;
        }
        $media = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
        return rtrim($media, '/') . '/catalog/product/' . ltrim($file, '/');
    }

    /**
     * Text from HTML: no tags, entities decoded, whitespace collapsed.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    public function plain($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', (string) $value);
        $text = (string) preg_replace('/<[^>]*>/', ' ', $text);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- plain text for checks and the feed, never output as HTML.
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text));
    }

    /**
     * Trimmed text, or null when empty.
     *
     * @param mixed $value Raw value.
     * @return string|null
     */
    private function text($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /**
     * An amount as a plain decimal string, or null when empty.
     *
     * @param mixed $value Raw value.
     * @return string|null
     */
    private function amount($value): ?string
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }
}
