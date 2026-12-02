<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: the public feed address, over HTTP.
 *
 *   php Test/Ci/feed-public.php <magento-root> <site-url>
 *
 * Turns the feed address on for every store view and checks: each store view has its own
 * random folder; the address serves the feed; the folders list nothing (index.html); a new
 * address stops the old one; turning the address off removes the copy at once; turning it
 * back on gives a new address; copies no store view owns are removed. Exit 1 on any failure.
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

use Chooza\AiReadyCatalog\Model\Config;
use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;

[, $root, $siteUrl] = $argv + [null, null, null];
require $root . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
};
// Status code of a GET (0 if the server can't be reached).
$get = static function (string $url): int {
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
    $body = @file_get_contents($url, false, $context);
    $line = $http_response_header[0] ?? '';
    return $body === false || !preg_match('/\s(\d{3})\s/', $line . ' ', $m) ? 0 : (int) $m[1];
};
$setPublic = static function (bool $on) use ($om): void {
    $om->get(WriterInterface::class)->save(Config::FEED_PUBLIC, $on ? '1' : '0');
    $om->get(ReinitableConfigInterface::class)->reinit();
};

$builder = $om->get(Builder::class);
$media = $om->get(Filesystem::class)->getDirectoryWrite(DirectoryList::MEDIA);
$stores = array_values(array_filter(
    $om->get(StoreManagerInterface::class)->getStores(false),
    static fn ($s) => (bool) $s->getIsActive()
));
$store = $stores[0];

$setPublic(true);
$builder->buildAll();
$urls = [];
foreach ($stores as $s) {
    $urls[(int) $s->getId()] = (string) ($builder->status((int) $s->getId())['url'] ?? '');
}
$url = $urls[(int) $store->getId()];
$check('the feed address is shown', $url !== '', $url === '' ? 'no address' : '');
$check('the feed address serves the feed', $url !== '' && $get($url) === 200);
$folders = array_map(static fn ($u) => basename(dirname($u)), array_filter($urls));
$check('each store view has its own random folder', count(array_unique($folders)) === count($folders), count($folders) . ' store views');
$folderUrl = dirname($url) . '/';
$check('the folder lists nothing', $get($folderUrl . 'index.html') === 200 && strpos((string) @file_get_contents($folderUrl), 'feed-') === false);
$check('the parent folder lists nothing', $get(dirname($folderUrl) . '/index.html') === 200);

// Copies no store view owns are removed on the next publish.
$media->writeFile(Builder::DIR . '/' . str_repeat('a', 32) . '/feed-old.jsonl', "{}\n");
$media->writeFile(Builder::DIR . '/' . basename(dirname($url)) . '/feed-renamed-view.jsonl', "{}\n");
$builder->publish($store);
$check('a folder no store view owns is removed', !$media->isExist(Builder::DIR . '/' . str_repeat('a', 32)));
$check('another file in a live folder is removed', !$media->isExist(Builder::DIR . '/' . basename(dirname($url)) . '/feed-renamed-view.jsonl'));
$check('the live copy stays', $get($url) === 200);

// A new address: the old one stops working.
$new = $builder->regenerate($store);
$check('a new address is made', $new !== '' && $new !== $url);
$check('the new address serves the feed', $get($new) === 200);
$check('the old address stops working', $get($url) === 404, (string) $get($url));
$check('the screen shows the new address', ($builder->status((int) $store->getId())['url'] ?? '') === $new);

// Off: removed at once (the settings-saved observer calls publishAll).
$setPublic(false);
$builder->publishAll();
$check('turned off: the address stops working', $get($new) === 404);
$check('turned off: no copy left', !$media->isExist(Builder::DIR . '/' . basename(dirname($new))));
$check('turned off: no address shown', ($builder->status((int) $store->getId())['url'] ?? '') === '');

// Back on: a new address, not the old one.
$setPublic(true);
$builder->publishAll();
$again = (string) ($builder->status((int) $store->getId())['url'] ?? '');
$check('turned back on: a new address', $again !== '' && $again !== $new && $again !== $url);
$check('turned back on: it serves the feed', $get($again) === 200);

$setPublic(false);
$builder->publishAll();

$failed = array_filter($checks, static fn ($c) => !$c['ok']);
foreach ($checks as $c) {
    printf("%s %s%s\n", $c['ok'] ? 'ok  ' : 'FAIL', $c['check'], $c['detail'] !== '' ? " ({$c['detail']})" : '');
}
exit($failed === [] ? 0 : 1);
