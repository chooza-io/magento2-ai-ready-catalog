<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: builds the synthetic test catalog in an installed Magento (never a real store).
 *
 *   php Test/Ci/synthetic.php <magento-root> <catalog.json.gz>
 *
 * Two websites, one per language: "syn_en" (store view syn_en) and "syn_ar" (store view
 * syn_ar, locale ar_SA), each with its own root category. Every invented product goes into
 * the website of its language, through Magento's own product import. The colour, size and
 * material attributes are Magento's (from the Luma sample data, created if missing); the
 * other attributes are created here.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

// phpcs:disable -- CI script run from the command line, never loaded by Magento.

// Command line only: never run from a web request, even if vendor/ is reachable.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

use Magento\Catalog\Model\Product;
use Magento\Eav\Setup\EavSetup;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Filesystem;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\Store\Model\ScopeInterface;

[, $root, $catalogFile] = $argv + [null, null, null];
if (!$root || !$catalogFile) {
    fwrite(STDERR, "Usage: php synthetic.php <magento-root> <catalog.json.gz>\n");
    exit(2);
}
require $root . '/app/bootstrap.php';
$bootstrap = Bootstrap::create(BP, $_SERVER);
$om = $bootstrap->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
// Setting the area doesn't load its DI configuration; the import's media plugins need it.
$om->configure($om->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('adminhtml'));
// Admin scope (store 0): names saved here are the ones the product import looks categories up by.
$om->get(\Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore(0);

$catalog = json_decode((string) gzdecode((string) file_get_contents($catalogFile)), true);
$products = $catalog['products'];

// --- Websites, store views and root categories -------------------------------------------
$languages = ['en' => ['code' => 'syn_en', 'locale' => 'en_US', 'name' => 'Synthetic EN'],
    'ar' => ['code' => 'syn_ar', 'locale' => 'ar_SA', 'name' => 'Synthetic AR']];
$writer = $om->get(WriterInterface::class);
foreach ($languages as $lang => $info) {
    $rootCategory = $om->create(\Magento\Catalog\Model\Category::class)
        ->getCollection()->addAttributeToFilter('name', $info['name'])->addAttributeToFilter('level', 1)->getFirstItem();
    if (!$rootCategory->getId()) {
        $rootCategory = $om->create(\Magento\Catalog\Model\Category::class);
        $rootCategory->setName($info['name'])->setIsActive(true)->setParentId(1)->setPath('1')->setIncludeInMenu(true);
        $om->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class)->save($rootCategory);
    }
    $website = $om->create(\Magento\Store\Model\Website::class)->load($info['code'], 'code');
    if (!$website->getId()) {
        $website->setCode($info['code'])->setName($info['name'])->save();
        $group = $om->create(\Magento\Store\Model\Group::class);
        $group->setWebsiteId($website->getId())->setName($info['name'])->setRootCategoryId($rootCategory->getId())
            ->setCode($info['code'] . '_group')->save();
        $store = $om->create(\Magento\Store\Model\Store::class);
        $store->setCode($info['code'])->setWebsiteId($website->getId())->setGroupId($group->getId())
            ->setName($info['name'])->setIsActive(1)->save();
        $group->setDefaultStoreId($store->getId())->save();
        $website->setDefaultGroupId($group->getId())->save();
        $writer->save('general/locale/code', $info['locale'], ScopeInterface::SCOPE_STORES, (int) $store->getId());
    }
    $languages[$lang]['rootId'] = (int) $rootCategory->getId();
}

// --- Categories, made here with a Latin URL key ----------------------------------------------
// Magento can't build a URL key from an Arabic name ("Invalid URL key"), so categories are not
// left to the import: they're made here, and products are linked to them after the import.
$categoryIds = [];
foreach ($products as $p) {
    if ($p['category'] !== '') {
        $categoryIds[$p['language']][$p['category']] = 0;
    }
}
foreach ($categoryIds as $lang => $names) {
    $rootId = $languages[$lang]['rootId'];
    $index = 0;
    foreach (array_keys($names) as $name) {
        $index++;
        $category = $om->create(\Magento\Catalog\Model\Category::class)->getCollection()->setStoreId(0)
            ->addAttributeToFilter('name', $name)->addAttributeToFilter('parent_id', $rootId)->getFirstItem();
        if (!$category->getId()) {
            // As Magento's own import makes a category (the parent's path, to which save() adds
            // the new id; store 0). Made through the repository, the path wasn't below the root.
            $category = $om->create(\Magento\Catalog\Model\Category::class);
            $category->setPath('1/' . $rootId)->setParentId($rootId)->setName($name)
                ->setUrlKey('syn-' . $lang . '-' . $index)->setIsActive(true)->setIncludeInMenu(true)
                ->setAttributeSetId($category->getDefaultAttributeSetId())->setStoreId(0);
            $category->save();
        }
        $categoryIds[$lang][$name] = (int) $category->getId();
    }
}
// The module reads a store view's categories by path below its root: stop here if any isn't.
$categoryTable = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
foreach ($categoryIds as $lang => $ids) {
    $paths = $categoryTable->fetchPairs(
        $categoryTable->select()->from($categoryTable->getTableName('catalog_category_entity'), ['entity_id', 'path'])
            ->where('entity_id IN (?)', array_values($ids))
    );
    foreach ($paths as $id => $path) {
        if (strpos((string) $path, '1/' . $languages[$lang]['rootId'] . '/') !== 0) {
            fwrite(STDERR, "Category $id ($lang) has path $path, not below root " . $languages[$lang]['rootId'] . ".\n");
            exit(1);
        }
    }
}

// --- Attributes -------------------------------------------------------------------------
$eav = $om->create(EavSetup::class, ['setup' => $om->get(ModuleDataSetupInterface::class)]);
$textAttribute = static function (string $code, string $label, bool $visible) use ($eav): void {
    if (!$eav->getAttributeId(Product::ENTITY, $code)) {
        $eav->addAttribute(Product::ENTITY, $code, [
            'type' => 'varchar', 'label' => $label, 'input' => 'text', 'required' => false,
            'user_defined' => true, 'global' => \Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface::SCOPE_STORE,
            'visible_on_front' => $visible, 'used_in_product_listing' => false, 'group' => 'General',
        ]);
    }
};
foreach (['brand' => 'Brand', 'gtin' => 'GTIN', 'mpn' => 'MPN', 'length' => 'Length', 'width' => 'Width', 'height' => 'Height'] as $code => $label) {
    $textAttribute($code, $label, false);
}
$extras = ['Pattern' => 'syn_pattern', 'Season' => 'syn_season', 'Care' => 'syn_care', 'Origin' => 'syn_origin', 'Fit' => 'syn_fit',
    'النقشة' => 'syn_pattern', 'الموسم' => 'syn_season', 'العناية' => 'syn_care', 'المنشأ' => 'syn_origin', 'القصة' => 'syn_fit'];
foreach (array_unique($extras) as $code) {
    $textAttribute($code, ucfirst(substr($code, 4)), true);
}
$optionAttributes = ['Colour' => 'color', 'اللون' => 'color', 'Size' => 'size', 'المقاس' => 'size', 'Material' => 'material', 'الخامة' => 'material'];
foreach (['color' => 'select', 'size' => 'select', 'material' => 'multiselect'] as $code => $input) {
    if (!$eav->getAttributeId(Product::ENTITY, $code)) {
        $eav->addAttribute(Product::ENTITY, $code, [
            'type' => $input === 'select' ? 'int' : 'varchar', 'label' => ucfirst($code), 'input' => $input,
            'backend' => $input === 'multiselect' ? \Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend::class : '',
            'required' => false, 'user_defined' => true, 'filterable' => 1, 'visible_on_front' => true,
            'global' => \Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface::SCOPE_GLOBAL, 'group' => 'General',
        ]);
    }
    // In the Default set too (Luma puts them in its own sets).
    $eav->addAttributeToSet(Product::ENTITY, 'Default', 'General', $code);
    // No default value: the import gives every new product an attribute's default when its row
    // doesn't name it (Luma's install leaves color "Black", size "55 cm"), and the catalog's
    // expected statuses say a product without a colour has none.
    $eav->updateAttribute(Product::ENTITY, $code, 'default_value', null);
}
// Every option value the catalog uses.
$values = ['color' => [], 'size' => [], 'material' => []];
foreach ($products as $p) {
    foreach ($p['attributes'] as $name => $value) {
        if (isset($optionAttributes[$name]) && $value !== '') {
            $values[$optionAttributes[$name]][$value] = true;
        }
    }
    foreach ($p['items'] as $item) {
        foreach ($item['options'] ?? [] as $name => $value) {
            if (isset($optionAttributes[$name]) && $value !== '') {
                $values[$optionAttributes[$name]][$value] = true;
            }
        }
    }
}
$optionManagement = $om->get(\Magento\Eav\Api\AttributeOptionManagementInterface::class);
foreach ($values as $code => $labels) {
    $existing = [];
    foreach ($optionManagement->getItems(Product::ENTITY, $code) as $option) {
        $existing[(string) $option->getLabel()] = true;
    }
    $missing = array_values(array_diff(array_keys($labels), array_keys($existing)));
    if ($missing !== []) {
        $eav->addAttributeOption(['attribute_id' => $eav->getAttributeId(Product::ENTITY, $code), 'values' => $missing]);
    }
}

// --- Images: tiny PNGs in the import folder (pub/media/import) -------------------------------
$media = $om->get(Filesystem::class)->getDirectoryWrite(DirectoryList::MEDIA);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
for ($i = 0; $i < 4; $i++) {
    $media->writeFile("import/chooza-ci-$i.png", $png);
}

// --- The import file ------------------------------------------------------------------------
$var = $om->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
$var->create('chooza-ci');
$csvPath = 'chooza-ci/synthetic.csv';
$stream = $var->openFile($csvPath, 'w');
$columns = ['sku', 'store_view_code', 'attribute_set_code', 'product_type', 'categories', 'product_websites', 'name',
    'description', 'short_description', 'weight', 'product_online', 'visibility', 'price', 'special_price', 'url_key',
    'qty', 'is_in_stock', 'allow_backorders', 'use_config_backorders', 'base_image', 'small_image', 'thumbnail_image',
    'additional_images', 'additional_attributes', 'configurable_variations', 'configurable_variation_labels'];
$stream->writeCsv($columns);
$attributeText = static function (array $pairs): string {
    $out = [];
    foreach ($pairs as $code => $value) {
        if ($value !== '' && $value !== null) {
            $out[] = $code . '=' . str_replace([',', '='], ' ', (string) $value);
        }
    }
    return implode(',', $out);
};
$rowFor = static function (array $p, array $item, string $type, string $visibility, array $extraAttrs) use ($languages, $columns, $attributeText): array {
    $info = $languages[$p['language']];
    $stock = $item['stock'];
    $gallery = [];
    // Extra images on the product a shopper sees (a child shows its parent's, as in the rules).
    $galleryCount = $visibility === 'Not Visible Individually' ? 0 : (int) $p['gallery'];
    for ($g = 0; $g < $galleryCount; $g++) {
        $gallery[] = 'chooza-ci-' . (($g % 3) + 1) . '.png';
    }
    $attrs = [
        'brand' => $p['brand'], 'gtin' => $item['gtin'], 'mpn' => $item['mpn'],
        'length' => $item['virtual'] ? '' : $item['length'], 'width' => $item['virtual'] ? '' : $item['width'],
        'height' => $item['virtual'] ? '' : $item['height'],
    ] + $extraAttrs;
    $row = [
        'sku' => $item['sku'],
        'store_view_code' => '',
        'attribute_set_code' => 'Default',
        'product_type' => $type,
        'categories' => '', // linked after the import (see "Categories" above)
        'product_websites' => $info['code'],
        'name' => $item['title'],
        'description' => $type === 'configurable' ? $p['description'] : ($item['description'] !== '' ? $item['description'] : ($visibility === 'Not Visible Individually' ? '' : $p['description'])),
        'short_description' => $visibility === 'Not Visible Individually' ? '' : $p['shortDescription'],
        'weight' => $item['virtual'] || $type === 'configurable' ? '' : $item['weight'],
        'product_online' => '1',
        'visibility' => $visibility,
        'price' => $type === 'configurable' ? '' : ($item['regularPrice'] !== '' ? $item['regularPrice'] : '0'),
        'special_price' => $type === 'configurable' ? '' : $item['salePrice'],
        'url_key' => strtolower($item['sku']),
        'qty' => $type === 'configurable' ? '' : ($stock === 'instock' ? '100' : '0'),
        'is_in_stock' => $stock === 'outofstock' ? '0' : '1',
        'allow_backorders' => $stock === 'onbackorder' ? '1' : '0',
        'use_config_backorders' => $stock === 'onbackorder' ? '0' : '1',
        'base_image' => $item['image'] ? 'chooza-ci-0.png' : '',
        'small_image' => $item['image'] ? 'chooza-ci-0.png' : '',
        'thumbnail_image' => $item['image'] ? 'chooza-ci-0.png' : '',
        'additional_images' => implode(',', $gallery),
        'additional_attributes' => $attributeText($attrs),
        'configurable_variations' => '',
        'configurable_variation_labels' => '',
    ];
    return array_map(static fn ($c) => $row[$c], $columns);
};
$skuCategory = []; // sku => category id, for the links made after the import
foreach ($products as $p) {
    if ($p['category'] !== '') {
        $skuCategory[$p['sku']] = $categoryIds[$p['language']][$p['category']];
        foreach ($p['items'] as $item) {
            $skuCategory[$item['sku']] = $categoryIds[$p['language']][$p['category']];
        }
    }
    $extraAttrs = [];
    foreach ($p['attributes'] as $name => $value) {
        $code = $optionAttributes[$name] ?? ($extras[$name] ?? null);
        if ($code !== null) {
            $extraAttrs[$code] = $value;
        }
    }
    if ($p['type'] === 'simple') {
        $item = $p['items'][0];
        $stream->writeCsv($rowFor($p, $item, $item['virtual'] ? 'virtual' : 'simple', 'Catalog, Search', $extraAttrs));
        continue;
    }
    $variations = [];
    foreach ($p['items'] as $item) {
        $options = [];
        foreach ($item['options'] as $name => $value) {
            $options[$optionAttributes[$name]] = $value;
        }
        $stream->writeCsv($rowFor($p, $item, $item['virtual'] ? 'virtual' : 'simple', 'Not Visible Individually', $options + $extraAttrs));
        $variations[] = 'sku=' . $item['sku'] . ',' . $attributeText($options);
    }
    // The parent has no image or identifiers of its own: each child is judged on its own.
    $parentItem = ['sku' => $p['sku'], 'title' => $p['title'], 'description' => $p['description'], 'gtin' => '', 'mpn' => '',
        'virtual' => false, 'length' => '', 'width' => '', 'height' => '', 'weight' => '', 'regularPrice' => '', 'salePrice' => '',
        'stock' => 'instock', 'image' => false];
    $row = $rowFor($p, $parentItem, 'configurable', 'Catalog, Search', $extraAttrs);
    $row[array_search('configurable_variations', $columns, true)] = implode('|', $variations);
    $stream->writeCsv($row);
}
$stream->close();

// --- Import -------------------------------------------------------------------------------
$import = $om->create(Import::class);
$import->setData([
    'entity' => 'catalog_product',
    'behavior' => Import::BEHAVIOR_APPEND,
    Import::FIELD_NAME_VALIDATION_STRATEGY => 'validation-stop-on-errors',
    Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
    Import::FIELD_FIELD_SEPARATOR => ',',
    Import::FIELD_FIELD_MULTIPLE_VALUE_SEPARATOR => ',',
]);
$source = $om->create(Csv::class, [
    'file' => 'var/' . $csvPath,
    'directory' => $om->get(Filesystem::class)->getDirectoryRead(DirectoryList::ROOT),
]);
$valid = $import->validateSource($source);
$errors = $import->getErrorAggregator();
if (!$valid || $errors->getErrorsCount() > 0) {
    foreach (array_slice($errors->getAllErrors(), 0, 30) as $error) {
        fwrite(STDERR, sprintf("row %s: %s %s\n", $error->getRowNumber(), $error->getErrorMessage(), $error->getErrorDescription()));
    }
    fwrite(STDERR, "Import validation failed.\n");
    exit(1);
}
$started = microtime(true);
$import->importSource();
$import->invalidateIndex();
if ($import->getErrorAggregator()->getErrorsCount() > 0) {
    foreach (array_slice($import->getErrorAggregator()->getAllErrors(), 0, 30) as $error) {
        fwrite(STDERR, sprintf("row %s: %s\n", $error->getRowNumber(), $error->getErrorMessage()));
    }
    // Magento logs the cause (e.g. why an image was refused) rather than returning it.
    $log = $root . '/var/log/exception.log';
    if (is_file($log)) {
        fwrite(STDERR, "--- end of var/log/exception.log ---\n" . implode('', array_slice((array) file($log), -40)));
    }
    exit(1);
}
printf("Imported %d products (%d rows) in %d s.\n", count($products), $import->getProcessedRowsCount(), (int) (microtime(true) - $started));

// --- Category links (the indexers run after this script) -------------------------------------
$connection = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
$productTable = $connection->getTableName('catalog_product_entity');
$idsBySku = $connection->fetchPairs(
    $connection->select()->from($productTable, ['sku', 'entity_id'])->where('sku IN (?)', array_keys($skuCategory))
);
$links = [];
foreach ($skuCategory as $sku => $categoryId) {
    if (!isset($idsBySku[$sku])) {
        fwrite(STDERR, "Product $sku wasn't imported.\n");
        exit(1);
    }
    $links[] = ['category_id' => $categoryId, 'product_id' => (int) $idsBySku[$sku], 'position' => 0];
}
foreach (array_chunk($links, 1000) as $chunk) {
    $connection->insertOnDuplicate($connection->getTableName('catalog_category_product'), $chunk, ['position']);
}
printf("Linked %d products to %d categories.\n", count($links), count(array_unique(array_column($links, 'category_id'))));

// What the module will see: each store view's root, the categories below it, one product's links.
$storeManager = $om->get(\Magento\Store\Model\StoreManagerInterface::class);
foreach ($languages as $lang => $info) {
    $store = $storeManager->getStore($info['code']);
    $rootId = (int) $store->getRootCategoryId();
    $below = $connection->fetchAll(
        $connection->select()->from($connection->getTableName('catalog_category_entity'), ['entity_id', 'path', 'level'])
            ->where('path LIKE ?', '1/' . $rootId . '/%')->limit(3)
    );
    $sku = (string) array_search(reset($categoryIds[$lang]), $skuCategory, true);
    $product = $om->create(\Magento\Catalog\Model\Product::class)->load($idsBySku[$sku] ?? 0);
    printf(
        "%s: root %d (made %d), categories below it: %s; %s has category ids [%s]\n",
        $info['code'],
        $rootId,
        $info['rootId'],
        json_encode($below),
        $sku,
        implode(',', (array) $product->getCategoryIds())
    );
}
