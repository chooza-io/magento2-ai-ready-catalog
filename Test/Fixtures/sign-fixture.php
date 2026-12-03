<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * Prints signatures made by the module's Signer from a fixed seed, and a product payload
 * made by its Sync, for the test that checks Chooza accepts them (the same as the
 * WooCommerce plugin's fixture). Plain PHP, run from the command line.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

// phpcs:disable -- CLI test fixture, never loaded by Magento.

// Command line only: never run from a web request, even if vendor/ is reachable.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 2) . '/Model/Connect/Signer.php';
require dirname(__DIR__, 2) . '/Model/Connect/Sync.php';

use Chooza\AiReadyCatalog\Model\Connect\Signer;
use Chooza\AiReadyCatalog\Model\Connect\Sync;

$signer = new Signer();
// payload() uses none of Sync's services.
$sync = (new ReflectionClass(Sync::class))->newInstanceWithoutConstructor();
$pair = sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32));
$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
$body = json_encode(
    ['items' => [['seq' => 1700000000001, 'product' => ['id' => '42', 'title' => "\u{00DC}n\u{00EF}code \u{2713} \u{0645}\u{0631}\u{062D}\u{0628}\u{0627}"]]]],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
// A mapped item as the Mapper builds it, plus a key Chooza doesn't know, which the payload must drop.
$mapped = [
    'id' => '43',
    'kind' => 'variation',
    'groupId' => '40',
    'language' => 'ar',
    'url' => 'https://shop.example.com/dress.html',
    'title' => str_repeat('T', 1200),
    'description' => 'Plain text.',
    'shortDescription' => '',
    'price' => '49.5',
    'currency' => 'USD',
    'availability' => 'in_stock',
    'imageUrl' => null,
    'additionalImageUrls' => [],
    'brand' => null,
    'gtin' => '4006381333931',
    'mpn' => null,
    'category' => 'Dresses',
    'attributes' => [],
    'variationAttributes' => ['Size' => 'M', 'Colour' => null],
    'physical' => true,
    'weight' => '0.4',
    'unknownExtra' => 'dropped',
];
$payload = json_encode(
    ['items' => [['seq' => 1700000000002, 'product' => $sync->payload($mapped)]]],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
$connection = '0b8f2c1e-1111-4a4a-9a9a-000000000001';
$challenge = 'aBcD_eFgH-1234567890xyz';
echo json_encode([
    'publicKey' => base64_encode(sodium_crypto_sign_publickey($pair)),
    'method' => 'POST',
    'path' => '/api/extension/v1/products',
    'timestamp' => '1700000000',
    'body' => $body,
    'signature' => $signer->signRequest($secret, 'POST', '/api/extension/v1/products', '1700000000', $body),
    'connection' => $connection,
    'challenge' => $challenge,
    'challengeSignature' => $signer->signChallenge($secret, $connection, $challenge),
    'payload' => $payload,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
