<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: a stand-in for Chooza's extension API, so Connect is tested without any real
 * Chooza server. Run with PHP's built-in server:
 *
 *   CHOOZA_STUB_DIR=<dir> php -S 127.0.0.1:8099 Test/Ci/chooza-stub.php
 *
 * It checks every request's signature with the public key the module sent at connect
 * (<dir>/public-key.txt), and every request body against Chooza's own request schemas
 * (api-schemas.json, generated from the server's validation: a body the server would refuse
 * is refused here too, with 400 invalid_body). It logs each request to <dir>/requests.jsonl,
 * with any schema errors, and answers with the shapes Chooza's API answers with.
 *
 * The schemas are checked with justinrainbow/json-schema, which every Magento install has
 * (CHOOZA_STUB_AUTOLOAD: Magento's vendor/autoload.php; default: the server's folder).
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

// phpcs:disable -- CI script run from the command line, never loaded by Magento.

// PHP's built-in test server only (php -S): never run from a real web server.
if (PHP_SAPI !== 'cli-server') {
    exit(1);
}

$dir = (string) getenv('CHOOZA_STUB_DIR');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = (string) file_get_contents('php://input');
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);

$publicKey = is_file($dir . '/public-key.txt') ? trim((string) file_get_contents($dir . '/public-key.txt')) : '';
$timestamp = (string) ($headers['x-chooza-timestamp'] ?? '');
$signature = base64_decode((string) ($headers['x-chooza-signature'] ?? ''), true);
$canonical = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $raw);
$signed = $publicKey !== '' && $signature !== false && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
    && sodium_crypto_sign_verify_detached($signature, $canonical, (string) base64_decode($publicKey, true))
    && abs(time() - (int) $timestamp) < 300;

$body = json_decode($raw, true);

// The body against the server's schema for this path. Decoded as objects, so {} and [] stay
// different, as they are for the server.
$route = substr($path, strlen('/api/extension/v1'));
$schemas = json_decode((string) file_get_contents(__DIR__ . '/api-schemas.json'));
$schemaErrors = [];
if (!is_object($schemas) || !isset($schemas->paths)) {
    $schemaErrors[] = 'api-schemas.json is missing or unreadable';
} elseif (!isset($schemas->paths->{$route})) {
    $schemaErrors[] = 'no such endpoint';
} elseif ($method !== 'POST') {
    $schemaErrors[] = 'POST only';
} else {
    require_once (string) (getenv('CHOOZA_STUB_AUTOLOAD') ?: getcwd() . '/vendor/autoload.php');
    $data = json_decode($raw);
    if ($raw === '' || json_last_error() !== JSON_ERROR_NONE) {
        $schemaErrors[] = 'body: not JSON';
    } else {
        $validator = new \JsonSchema\Validator();
        $validator->validate($data, $schemas->paths->{$route});
        foreach ($validator->getErrors() as $error) {
            $schemaErrors[] = ($error['property'] !== '' ? $error['property'] : 'body') . ': ' . $error['message'];
        }
    }
}

file_put_contents($dir . '/requests.jsonl', json_encode([
    'method' => $method,
    'path' => $path,
    'connection' => $headers['x-chooza-connection'] ?? '',
    'signed' => $signed,
    'schemaErrors' => $schemaErrors,
    'body' => $body,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

header('Content-Type: application/json');
if (strpos($path, '/api/extension/v1/') !== 0) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    return true;
}
if (!$signed) {
    http_response_code(401);
    echo json_encode(['error' => 'bad_signature']);
    return true;
}
if ($schemaErrors !== []) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_body', 'message' => $schemaErrors[0]]);
    return true;
}
$state = is_file($dir . '/state.json') ? json_decode((string) file_get_contents($dir . '/state.json'), true) : [];
$state['products'] = $state['products'] ?? [];
switch (substr($path, strlen('/api/extension/v1'))) {
    case '/sync/start':
        $state['products'] = [];
        $reply = ['ok' => true];
        break;
    case '/products':
        foreach ((array) ($body['items'] ?? []) as $item) {
            $state['products'][(string) ($item['product']['id'] ?? '')] = true;
        }
        $reply = ['ok' => true, 'accepted' => count((array) ($body['items'] ?? []))];
        break;
    case '/products/delete':
        foreach ((array) ($body['items'] ?? []) as $item) {
            unset($state['products'][(string) ($item['id'] ?? '')]);
        }
        $reply = ['ok' => true];
        break;
    case '/sync/finish':
    case '/sync/status':
        $n = count($state['products']);
        $reply = ['ok' => true, 'removed' => 0, 'import' => 'started', 'accepted' => $n, 'refused' => 0, 'limit' => 1000000,
            'total' => (int) ($body['total'] ?? $n), 'overLimit' => 0,
            'skipped' => ['products' => 0, 'inStock' => 0, 'reasons' => new stdClass()], 'pending' => false];
        break;
    default:
        $reply = ['ok' => true];
}
file_put_contents($dir . '/state.json', json_encode($state));
echo json_encode($reply);
return true;
