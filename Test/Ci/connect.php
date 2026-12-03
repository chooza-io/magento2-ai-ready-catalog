<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: Connect against the stand-in API (chooza-stub.php), never a real Chooza server.
 *
 *   php Test/Ci/connect.php <magento-root> <stub-dir> <stub-url> <site-url>
 *
 * Connects the default store view, checks the domain-check endpoint over HTTP, runs a full
 * sync, checks what reached the stub (every request signed, start ... finish, every item of
 * the store view, only the shared shape's keys), then disconnects. Exit 1 on any failure.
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
use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Connect\Sync;
use Chooza\AiReadyCatalog\Model\Report\Summary;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\DeploymentConfig\Writer as DeploymentWriter;
use Magento\Framework\App\State;
use Magento\Framework\Config\File\ConfigFilePool;
use Magento\Store\Model\StoreManagerInterface;

[, $root, $stubDir, $stubUrl, $siteUrl] = $argv + [null, null, null, null, null];
require $root . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

$checks = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
};

// Chooza's address can only be changed in app/etc/env.php (or in developer mode): a value
// in the database, which an admin or a leaked database could set, is ignored.
$om->get(WriterInterface::class)->save(Config::API_BASE, 'https://evil.example.test');
$om->get(ReinitableConfigInterface::class)->reinit();
$developer = $om->get(State::class)->getMode() === State::MODE_DEVELOPER;
if (!$developer) {
    $check('a database value for the API address is ignored', $om->get(Config::class)->apiBase() === 'https://chooza.io');
}
$om->get(WriterInterface::class)->delete(Config::API_BASE);
$om->get(DeploymentWriter::class)->saveConfig([ConfigFilePool::APP_ENV => ['chooza_arc' => ['api_base' => rtrim($stubUrl, '/')]]], true);
$om->get(DeploymentConfig::class)->resetData();
$om->get(ReinitableConfigInterface::class)->reinit();
$check('env.php sets the API address', $om->get(Config::class)->apiBase() === rtrim($stubUrl, '/'));
@unlink($stubDir . '/requests.jsonl');

$connection = $om->get(Connection::class);
$sync = $om->get(Sync::class);
$storeId = (int) $om->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
$id = '0b8f2c1e-1111-4a4a-9a9a-000000000002';
$attacker = '0b8f2c1e-1111-4a4a-9a9a-000000000666';
$verifyAs = static function (string $connectionId) use ($siteUrl) {
    return @file_get_contents(rtrim($siteUrl, '/') . '/chooza_arc/connect/verify?' . http_build_query(['connection' => $connectionId, 'challenge' => 'aBcD_eFgH-1234567890xyz']));
};

// The domain check signs for one connection per connect attempt: the first one asked about.
$begun = $connection->begin($storeId);
$check('verify: an attacker connection asked first is signed', $verifyAs($attacker) !== false);
$check('verify: then ours is refused', $verifyAs($id) === false);
$check('return: ours after the attacker signed is refused', !$connection->complete($begun['state'], $id, true));
$check('return: the refused attempt is cleared', !$connection->isPendingState($begun['state']));

$begun = $connection->begin($storeId);
file_put_contents($stubDir . '/public-key.txt', $begun['public']);
$check('verify: ours signed during the attempt', $verifyAs($id) !== false);
$check('verify: any other connection refused during the attempt', $verifyAs($attacker) === false);
$check('a wrong state is refused', !$connection->complete('wrong-state', $id, true));
$check('the right state connects', $connection->complete($begun['state'], $id, true));
$check('connected, verified', $connection->isConnected() && $connection->state()['verified'] === true);

// The domain check, over HTTP as Chooza calls it.
$challenge = 'aBcD_eFgH-1234567890xyz';
$answer = json_decode((string) @file_get_contents(rtrim($siteUrl, '/') . '/chooza_arc/connect/verify?' . http_build_query(['connection' => $id, 'challenge' => $challenge])), true);
$signature = base64_decode((string) ($answer['signature'] ?? ''), true);
$check(
    'verify endpoint signs the challenge with the connected key',
    $signature !== false && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
        && sodium_crypto_sign_verify_detached($signature, "chooza-verify\n$id\n$challenge", (string) base64_decode($begun['public'], true))
);
$other = @file_get_contents(rtrim($siteUrl, '/') . '/chooza_arc/connect/verify?' . http_build_query(['connection' => '0b8f2c1e-1111-4a4a-9a9a-000000000009', 'challenge' => $challenge]));
$check('verify endpoint refuses another connection', $other === false);

$sync->startFull();
$check('full sync finishes', $sync->fullNow() === 'done');

$requests = array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents($stubDir . '/requests.jsonl'))));
$paths = array_column($requests, 'path');
$check('every request is signed', $requests !== [] && !in_array(false, array_column($requests, 'signed'), true));
$invalid = array_filter($requests, static fn ($r) => ($r['schemaErrors'] ?? ['not checked']) !== []);
$check(
    "every request matches the server's own request schema",
    $requests !== [] && $invalid === [],
    implode('; ', array_map(static fn ($r) => $r['path'] . ': ' . implode(', ', (array) ($r['schemaErrors'] ?? ['not checked'])), array_slice($invalid, 0, 3)))
);
$check('starts with /sync/start, ends with /sync/finish', ($paths[0] ?? '') === '/api/extension/v1/sync/start' && end($paths) === '/api/extension/v1/sync/finish');
$sent = [];
$allowed = array_merge(array_keys(Sync::TEXT_LIMITS), ['kind', 'price', 'length', 'width', 'height', 'weight', 'physical', 'additionalImageUrls', 'attributes', 'variationAttributes']);
$badKeys = [];
foreach ($requests as $r) {
    if ($r['path'] === '/api/extension/v1/products') {
        foreach ($r['body']['items'] as $item) {
            $sent[(string) $item['product']['id']] = true;
            $badKeys = array_merge($badKeys, array_diff(array_keys($item['product']), $allowed));
        }
    }
}
$report = $om->get(Summary::class)->items($storeId);
$want = array_column($report, 'id');
$missing = array_diff($want, array_keys($sent));
$check('every item of the store view is sent', $missing === [], count($sent) . ' sent, ' . count($want) . ' in the report');
$check('only the shared shape\'s keys', $badKeys === [], implode(',', array_unique($badKeys)));
$state = $connection->state();
$check('acceptance saved', (int) ($state['acceptance']['accepted'] ?? -1) === count($sent));

// The stand-in refuses what the server would refuse (so "matches" above means something).
$refused = static function (string $path, array $body) use ($connection): bool {
    $result = $connection->request('POST', $path, $body);
    return $result['code'] === 400 && $result['error'] === 'invalid_body';
};
$check('a body with an unknown field is refused (400 invalid_body)', $refused('/products', ['items' => [['seq' => PHP_INT_MAX >> 12, 'product' => ['id' => 'ci-1', 'colour_hex' => '#fff']]]]));
$check('attributes sent as a list, not an object, are refused', $refused('/products', ['items' => [['seq' => PHP_INT_MAX >> 12, 'product' => ['id' => 'ci-1', 'attributes' => ['red']]]]]));
$check('a sequence number of 0 is refused', $refused('/sync/start', ['seq' => 0]));
$check("a title over the server's limit is refused", $refused('/products', ['items' => [['seq' => PHP_INT_MAX >> 12, 'product' => ['id' => 'ci-1', 'title' => str_repeat('x', 1001)]]]]));

$result = $connection->request('POST', '/disconnect', ['deleteData' => false]);
$check('disconnect accepted', $result['ok']);
$sync->stop();
$connection->forget();
$after = @file_get_contents(rtrim($siteUrl, '/') . '/chooza_arc/connect/verify?' . http_build_query(['connection' => $id, 'challenge' => $challenge]));
$check('after disconnect the verify endpoint signs nothing', $after === false);

$failed = array_filter($checks, static fn ($c) => !$c['ok']);
foreach ($checks as $c) {
    printf("%s %s%s\n", $c['ok'] ? 'ok  ' : 'FAIL', $c['check'], $c['detail'] !== '' ? " ({$c['detail']})" : '');
}
exit($failed === [] ? 0 : 1);
