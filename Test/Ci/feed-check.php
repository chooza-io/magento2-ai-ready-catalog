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
 * Also checks that every item of a store view is either a row or counted as left out.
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
    $ok = $problems === [] && $rows === (int) $s['rows'] && $accounted === $items;
    printf(
        "%s store view %s: %d rows, %d left out, %d items in the report%s\n",
        $ok ? 'ok  ' : 'FAIL',
        $storeId,
        $rows,
        $s['excluded'],
        $items,
        $problems === [] ? '' : '; ' . implode('; ', array_slice($problems, 0, 10))
    );
    $failed = $failed || !$ok;
}
exit($failed ? 1 : 0);
