<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

// phpcs:disable -- CI script run from the command line, never loaded by Magento.

/*
 * CI only, on the CI store (never a real store), connected to the stand-in API: product
 * changes made the ways an admin makes them (edit, stock change, disable, mass "Update
 * attributes", delete) are recorded, rescanned, and sent to Connect as changes and deletes.
 *
 *   php Test/Ci/changes.php <magento-root> <stub-dir> <stub-url> <site-url>
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

use Chooza\AiReadyCatalog\Model\Changes;
use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\FlagManager;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

[, $root, $stubDir, $stubUrl, $siteUrl] = $argv + [null, null, null, null, null];
require $root . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
};
$requests = static function () use ($stubDir): array {
    $lines = array_filter(explode("\n", (string) @file_get_contents($stubDir . '/requests.jsonl')));
    return array_map(static fn ($l) => json_decode($l, true), $lines);
};

$connection = $om->get(Connection::class);
$sync = $om->get(Sync::class);
$flags = $om->get(FlagManager::class);
$summary = $om->get(Summary::class);
$storeId = (int) $om->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();

// Connected (as connect.php does it), with a full sync done.
$id = '0b8f2c1e-1111-4a4a-9a9a-000000000003';
$begun = $connection->begin($storeId);
file_put_contents($stubDir . '/public-key.txt', $begun['public']);
@file_get_contents(rtrim($siteUrl, '/') . '/chooza_arc/connect/verify?' . http_build_query(['connection' => $id, 'challenge' => 'aBcD_eFgH-1234567890xyz']));
$check('connected to the stand-in API', $connection->complete($begun['state'], $id, true) && $connection->isConnected());
$sync->startFull();
$check('full sync finishes', $sync->fullNow() === 'done');

// Five simple products of the default store view, one per kind of change.
$simple = [];
foreach ($summary->items($storeId) as $item) {
    if ($item['kind'] === 'simple' && (string) $item['parent_id'] === $item['id']) {
        $simple[] = (int) $item['id'];
    }
}
$simple = array_slice($simple, 0, 5);
$check('five simple products to change', count($simple) === 5);
[$edited, $stock, $disabled, $massDisabled, $deleted] = array_pad($simple, 5, 0);

$flags->deleteFlag(Changes::CHANGED_FLAG);
@unlink($stubDir . '/requests.jsonl');
$repository = $om->get(ProductRepositoryInterface::class);

// 1. Edit: a new name.
$product = $repository->getById($edited, true, 0, true);
$newName = 'Changed in CI ' . $edited;
$product->setName($newName);
$repository->save($product);
// 2. Stock: out of stock.
$registry = $om->get(StockRegistryInterface::class);
$sku = $repository->getById($stock)->getSku();
$stockItem = $registry->getStockItemBySku($sku);
$stockItem->setQty(0)->setIsInStock(false);
$registry->updateStockItemBySku($sku, $stockItem);
// 3. Disable, on the product page.
$product = $repository->getById($disabled, true, 0, true);
$product->setStatus(2);
$repository->save($product);
// 4. Disable with the grid's mass action ("Update attributes" / "Change status").
$om->get(ProductAction::class)->updateAttributes([$massDisabled], ['status' => 2], 0);
// 5. Delete.
$om->get(Registry::class)->register('isSecureArea', true, true);
$repository->deleteById($repository->getById($deleted)->getSku());

$changed = $flags->getFlagData(Changes::CHANGED_FLAG);
$changed = is_array($changed) ? array_map('intval', array_keys($changed)) : [];
foreach (['edit' => $edited, 'stock change' => $stock, 'disable' => $disabled, 'mass disable' => $massDisabled, 'delete' => $deleted] as $what => $productId) {
    $check("$what is recorded as a change", in_array($productId, $changed, true), "product $productId");
}

// What the cron job does every 5 minutes.
$processed = $om->get(Changes::class)->process();
$check('the changes are processed', $processed >= 5, "$processed products");

$upserts = [];
$deletes = [];
foreach ($requests() as $r) {
    if ($r['path'] === '/api/extension/v1/products') {
        foreach ($r['body']['items'] as $item) {
            $upserts[(string) $item['product']['id']] = $item['product'];
        }
    } elseif ($r['path'] === '/api/extension/v1/products/delete') {
        foreach ($r['body']['items'] as $item) {
            $deletes[(string) $item['id']] = true;
        }
    }
}
$check('edit: sent to Connect with the new name', ($upserts[(string) $edited]['title'] ?? '') === $newName, (string) ($upserts[(string) $edited]['title'] ?? 'not sent'));
$check('stock change: sent to Connect as out of stock', ($upserts[(string) $stock]['availability'] ?? '') === 'out_of_stock', (string) ($upserts[(string) $stock]['availability'] ?? 'not sent'));
foreach (['disable' => $disabled, 'mass disable' => $massDisabled, 'delete' => $deleted] as $what => $productId) {
    $check("$what: a delete is sent to Connect", isset($deletes[(string) $productId]) && !isset($upserts[(string) $productId]), "product $productId");
}
$signed = array_column($requests(), 'signed');
$check('every request is signed', $signed !== [] && !in_array(false, $signed, true));
$invalid = array_filter($requests(), static fn ($r) => ($r['schemaErrors'] ?? ['not checked']) !== []);
$check("every request matches the server's own request schema", $invalid === [], implode('; ', array_map(static fn ($r) => $r['path'] . ': ' . implode(', ', (array) ($r['schemaErrors'] ?? ['not checked'])), array_slice($invalid, 0, 3))));

// Rescanned: the report has the change, and no longer has what can't be listed.
$report = [];
foreach ($summary->items($storeId) as $item) {
    $report[$item['id']] = $item;
}
$check('rescan: the new name is in the report', ($report[(string) $edited]['item']['title'] ?? '') === $newName);
$check('rescan: the stock change is in the report', ($report[(string) $stock]['item']['availability'] ?? '') === 'out_of_stock', (string) ($report[(string) $stock]['item']['availability'] ?? 'missing'));
foreach (['disable' => $disabled, 'mass disable' => $massDisabled, 'delete' => $deleted] as $what => $productId) {
    $check("rescan: after $what the product is gone from the report", !isset($report[(string) $productId]));
}
$check('the feeds are marked for rebuilding', (int) $flags->getFlagData(Changes::FEED_DIRTY_FLAG) > 0);

// Left connected: the uninstall check (uninstall.sh) disconnects through the uninstall.
foreach ($checks as $c) {
    printf("%s %s%s\n", $c['ok'] ? 'ok  ' : 'FAIL', $c['check'], $c['detail'] !== '' ? " ({$c['detail']})" : '');
}
exit(array_filter($checks, static fn ($c) => !$c['ok']) === [] ? 0 : 1);
