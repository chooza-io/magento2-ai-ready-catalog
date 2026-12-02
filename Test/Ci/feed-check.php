<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: every row of the built feeds checked against the OpenAI product feed spec
 * (developers.openai.com/commerce/specs/file-upload/products), written out again here
 * rather than reusing the module's row builder.
 *
 *   php Test/Ci/feed-check.php <magento-root> <feed.json> <report.json>
 *
 * Also checks that every item of a store view is either a row or counted as left out, and
 * that the rows, the rows left out and each reason's count are what the source data gives.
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

[, $root, $feedFile, $reportFile] = $argv + [null, null, null, null];
$status = json_decode((string) file_get_contents($feedFile), true);
$report = json_decode((string) file_get_contents($reportFile), true);
require $root . '/app/bootstrap.php';
$om = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();

// --- Expected rows and reasons per store view, from the source data ------------------------
// Worked out here from the data the store was built from, not by the module's mapper: the
// synthetic catalog's source file for its two store views, and Magento's own product
// collection for the others (Luma). The rules are the feed's documented ones: a variation
// falls back to its parent's title, description, image and brand; its own price counts.
$plain = static function ($value): string {
    $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $text));
};
$expect = static function (array $item) use ($plain): array {
    $codes = [];
    $title = $plain($item['title']);
    if ($title === '') {
        $codes[] = 'no_title';
    } elseif (mb_strlen($title) > 150) {
        $codes[] = 'title_too_long';
    }
    $description = $plain($item['description']);
    if ($description === '') {
        $codes[] = 'no_description';
    } elseif (mb_strlen($description) > 5000) {
        $codes[] = 'description_too_long';
    }
    if (!$item['brand']) {
        $codes[] = 'no_brand';
    }
    if (!$item['image']) {
        $codes[] = 'no_image';
    }
    if ((float) $item['price'] <= 0) {
        $codes[] = 'no_price';
    }
    return $codes;
};
$expected = [];
$catalog = json_decode((string) gzdecode((string) file_get_contents(__DIR__ . '/../Fixtures/synthetic/catalog.json.gz')), true);
foreach ($report['codes'] as $storeId => $code) {
    $items = [];
    if (strpos((string) $code, 'syn_') === 0) {
        $lang = substr((string) $code, 4);
        foreach ($catalog['products'] as $p) {
            if ($p['language'] !== $lang) {
                continue;
            }
            foreach ($p['items'] as $i) {
                $items[] = [
                    'title' => $plain($i['title']) !== '' ? $i['title'] : $p['title'],
                    'description' => $plain($i['description']) !== '' ? $i['description'] : $p['description'],
                    'brand' => $plain($p['brand']) !== '',
                    'image' => (bool) $i['image'],
                    'price' => $i['regularPrice'] !== '' ? $i['regularPrice'] : '0',
                ];
            }
        }
    } else {
        $ids = [];
        foreach ($report['stores'][(string) $storeId]['items'] ?? [] as $i) {
            $ids[(int) $i['id']] = (int) $i['parent_id'];
        }
        $eav = $om->get(\Magento\Eav\Model\Config::class);
        $brandCodes = array_values(array_filter(['brand', 'manufacturer'], static fn ($c) => (bool) $eav->getAttribute('catalog_product', $c)->getId()));
        $data = [];
        foreach (array_chunk(array_unique(array_merge(array_keys($ids), array_values($ids))), 500) as $chunk) {
            $collection = $om->create(\Magento\Catalog\Model\ResourceModel\Product\Collection::class)
                ->setStoreId((int) $storeId)
                ->addAttributeToSelect(array_merge(['name', 'description', 'image', 'price'], $brandCodes))
                ->addIdFilter($chunk);
            foreach ($collection as $product) {
                $brand = false;
                foreach ($brandCodes as $c) {
                    $brand = $brand || trim((string) $product->getData($c)) !== '';
                }
                $image = (string) $product->getData('image');
                $data[(int) $product->getId()] = [
                    'title' => (string) $product->getName(),
                    'description' => (string) $product->getData('description'),
                    'brand' => $brand,
                    'image' => $image !== '' && $image !== 'no_selection',
                    'price' => (string) $product->getData('price'),
                ];
            }
        }
        foreach ($ids as $id => $parentId) {
            $own = $data[$id] ?? null;
            $parent = $data[$parentId] ?? $own;
            if ($own === null) {
                continue;
            }
            $items[] = [
                'title' => $plain($own['title']) !== '' ? $own['title'] : $parent['title'],
                'description' => $plain($own['description']) !== '' ? $own['description'] : $parent['description'],
                'brand' => $own['brand'] || $parent['brand'],
                'image' => $own['image'] || $parent['image'],
                'price' => $own['price'],
            ];
        }
    }
    $rows = 0;
    $reasons = [];
    foreach ($items as $item) {
        $codes = $expect($item);
        if ($codes === []) {
            ++$rows;
        }
        foreach ($codes as $c) {
            $reasons[$c] = ($reasons[$c] ?? 0) + 1;
        }
    }
    arsort($reasons);
    $expected[(string) $storeId] = ['rows' => $rows, 'excluded' => count($items) - $rows, 'reasons' => $reasons];
}

$required = ['item_id', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'availability', 'price', 'target_countries', 'store_country'];
$gtinOk = static function (string $g): bool {
    if (!preg_match('/^\d+$/', $g) || !in_array(strlen($g), [8, 12, 13, 14], true)) {
        return false;
    }
    $d = array_map('intval', str_split($g));
    $check = array_pop($d);
    $sum = 0;
    foreach (array_reverse($d) as $i => $n) {
        $sum += $n * ($i % 2 === 0 ? 3 : 1);
    }
    return (10 - $sum % 10) % 10 === $check;
};
$failed = false;
foreach ($status as $storeId => $s) {
    $problems = [];
    $rows = 0;
    $handle = fopen($root . '/var/' . $s['file'], 'r');
    while (($line = fgets($handle)) !== false) {
        $row = json_decode($line, true);
        ++$rows;
        foreach ($required as $field) {
            if (!isset($row[$field]) || $row[$field] === '' || $row[$field] === []) {
                $problems[] = "{$row['item_id']}: no $field";
            }
        }
        if (mb_strlen((string) ($row['title'] ?? '')) > 150) {
            $problems[] = "{$row['item_id']}: title over 150";
        }
        if (mb_strlen((string) ($row['description'] ?? '')) > 5000) {
            $problems[] = "{$row['item_id']}: description over 5000";
        }
        foreach (['url', 'image_url'] as $field) {
            if (!preg_match('#^https?://#', (string) ($row[$field] ?? ''))) {
                $problems[] = "{$row['item_id']}: $field not http(s)";
            }
        }
        if (!in_array($row['availability'] ?? '', ['in_stock', 'out_of_stock', 'pre_order', 'backorder'], true)) {
            $problems[] = "{$row['item_id']}: availability";
        }
        foreach (['price', 'sale_price'] as $field) {
            if (isset($row[$field]) && !preg_match('/^\d+(\.\d{2})? [A-Z]{3}$/', (string) $row[$field])) {
                $problems[] = "{$row['item_id']}: $field format";
            }
        }
        if (isset($row['gtin']) && !$gtinOk((string) $row['gtin'])) {
            $problems[] = "{$row['item_id']}: invalid gtin written";
        }
        if (!empty($row['listing_has_variations']) && empty($row['group_id'])) {
            $problems[] = "{$row['item_id']}: variation without group_id";
        }
    }
    fclose($handle);
    $items = count($report['stores'][(string) $storeId]['items'] ?? []);
    $accounted = $rows + (int) $s['excluded'];
    $want = $expected[(string) $storeId] ?? null;
    $got = (array) $s['reasons'];
    arsort($got);
    if ($want === null) {
        $problems[] = 'no expected counts for this store view';
    } elseif ($want['rows'] !== $rows || $want['excluded'] !== (int) $s['excluded'] || $want['reasons'] != $got) {
        $problems[] = sprintf(
            'expected %d rows, %d left out (%s); got %d, %d (%s)',
            $want['rows'],
            $want['excluded'],
            json_encode($want['reasons']),
            $rows,
            $s['excluded'],
            json_encode($got)
        );
    }
    $ok = $problems === [] && $rows === (int) $s['rows'] && $accounted === $items;
    printf(
        "%s store view %s: %d rows, %d left out (%s), %d items in the report, as the source data gives%s\n",
        $ok ? 'ok  ' : 'FAIL',
        $storeId,
        $rows,
        $s['excluded'],
        json_encode($got),
        $items,
        $problems === [] ? '' : '; ' . implode('; ', array_slice($problems, 0, 10))
    );
    $failed = $failed || !$ok;
}
exit($failed ? 1 : 0);
