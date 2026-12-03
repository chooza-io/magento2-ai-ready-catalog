<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: which products the feed, the report and Connect read.
 *
 *   php Test/Ci/visibility.php <magento-root>
 *
 * Creates four products for the default store view's website (a control; a disabled one; one
 * "Not Visible Individually"; one on another website only), then checks that only the control
 * reaches the module's product source and the built feed. Deletes them again. Exit 1 on any
 * failure.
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

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Chooza\AiReadyCatalog\Model\Product\Source;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Filesystem;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

[, $root] = $argv + [null, null];
require $root . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
};

$storeManager = $om->get(StoreManagerInterface::class);
$store = $storeManager->getDefaultStoreView();
$websiteId = (int) $store->getWebsiteId();
$otherWebsite = 0;
foreach ($storeManager->getWebsites() as $website) {
    if ((int) $website->getId() !== $websiteId) {
        $otherWebsite = (int) $website->getId();
        break;
    }
}
$repository = $om->get(ProductRepositoryInterface::class);
$builder = $om->get(Builder::class);
// Rows plus rows left out: every item the feed read (Luma has no brands, so the control
// product is counted as left out rather than written).
$read = static fn (array $s): int => (int) $s['rows'] + (int) $s['excluded'];
$before = $read($builder->build($store));
$cases = [
    'control' => [Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, $websiteId],
    'disabled' => [Status::STATUS_DISABLED, Visibility::VISIBILITY_BOTH, $websiteId],
    'not-visible' => [Status::STATUS_ENABLED, Visibility::VISIBILITY_NOT_VISIBLE, $websiteId],
    'other-website' => [Status::STATUS_ENABLED, Visibility::VISIBILITY_BOTH, $otherWebsite],
];
$ids = [];
foreach ($cases as $name => [$status, $visibility, $website]) {
    $product = $om->get(ProductFactory::class)->create();
    $product->setSku("chooza-ci-visibility-$name")
        ->setName("Chooza CI visibility $name")
        ->setAttributeSetId(4)
        ->setTypeId(Type::TYPE_SIMPLE)
        ->setPrice(10)
        ->setStatus($status)
        ->setVisibility($visibility)
        ->setWebsiteIds([$website])
        ->setDescription('A product for a CI check.')
        ->setUrlKey("chooza-ci-visibility-$name-" . time())
        ->setStockData(['use_config_manage_stock' => 1, 'qty' => 5, 'is_in_stock' => 1]);
    $ids[$name] = (int) $repository->save($product)->getId();
}

$found = array_map(
    static fn ($p) => (int) $p->getId(),
    $om->get(Source::class)->parents((int) $store->getId(), 0, 1000, array_values($ids))
);
$check('the control product is read', in_array($ids['control'], $found, true));
foreach (['disabled', 'not-visible', 'other-website'] as $name) {
    $check("a $name product is not read", !in_array($ids[$name], $found, true));
}

$status = $builder->build($store);
$feed = (string) $om->get(Filesystem::class)->getDirectoryRead(DirectoryList::VAR_DIR)->readFile($status['file']);
$check('the feed reads one more item (the control only)', $read($status) - $before === 1, ($read($status) - $before) . ' more');
foreach (['disabled', 'not-visible', 'other-website'] as $name) {
    $check("a $name product is not in the feed", strpos($feed, "Chooza CI visibility $name") === false);
}

$om->get(Registry::class)->register('isSecureArea', true);
foreach ($ids as $id) {
    $repository->deleteById($repository->getById($id)->getSku());
}

$failed = array_filter($checks, static fn ($c) => !$c['ok']);
foreach ($checks as $c) {
    printf("%s %s%s\n", $c['ok'] ? 'ok  ' : 'FAIL', $c['check'], $c['detail'] !== '' ? " ({$c['detail']})" : '');
}
exit($failed === [] ? 0 : 1);
