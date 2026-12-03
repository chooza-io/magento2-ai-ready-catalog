<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Connect;

use Chooza\AiReadyCatalog\Model\Config;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Connect to Chooza (optional): the connection's state, its keys and signed requests.
 * Nothing is sent to Chooza until the merchant clicks Connect; after that, only product
 * data and the store's address.
 *
 * The secret key is stored encrypted with Magento's EncryptorInterface (the store's own
 * crypt key) and never shown. If the key is lost or Chooza no longer accepts it, syncing
 * stops and the admin shows "Reconnect to Chooza" (no retries, no silent failure).
 */
class Connection
{
    public const STATE_FLAG = 'chooza_arc_connection';
    public const KEYS_FLAG = 'chooza_arc_keys';
    public const PENDING_FLAG = 'chooza_arc_connect_pending';
    public const SEQ_FLAG = 'chooza_arc_seq';
    public const API_PATH = '/api/extension/v1';
    /** Errors that mean Chooza no longer accepts this key: stop and ask to reconnect. */
    public const KEY_ERRORS = ['bad_signature', 'revoked', 'unknown_connection'];
    /** A connect attempt is valid this long. */
    public const PENDING_SECONDS = 1800;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var Signer
     */
    private $signer;

    /**
     * @var CurlFactory
     */
    private $curlFactory;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var Config
     */
    private $config;

    /**
     * @param FlagManager $flags Saved state.
     * @param EncryptorInterface $encryptor Magento's encryption.
     * @param Signer $signer Signatures.
     * @param CurlFactory $curlFactory HTTP client.
     * @param Json $json JSON.
     * @param Config $config The module's settings.
     */
    public function __construct(
        FlagManager $flags,
        EncryptorInterface $encryptor,
        Signer $signer,
        CurlFactory $curlFactory,
        Json $json,
        Config $config
    ) {
        $this->flags = $flags;
        $this->encryptor = $encryptor;
        $this->signer = $signer;
        $this->curlFactory = $curlFactory;
        $this->json = $json;
        $this->config = $config;
    }

    /**
     * Connection state ('' status: not connected).
     *
     * @return array
     */
    public function state(): array
    {
        $state = $this->flags->getFlagData(self::STATE_FLAG);
        return array_merge([
            'id' => '',
            'status' => '',
            'store_id' => 0,
            'verified' => false,
            'connected_at' => 0,
            'last_sync_at' => 0,
            'acceptance' => null,
            'error' => '',
        ], is_array($state) ? $state : []);
    }

    /**
     * Saves the connection state.
     *
     * @param array $state State.
     * @return void
     */
    public function saveState(array $state): void
    {
        $this->flags->saveFlag(self::STATE_FLAG, $state);
    }

    /**
     * Connected and syncing.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->state()['status'] === 'connected';
    }

    /**
     * Starts a connect: a fresh key pair and a random state, kept for 30 minutes.
     *
     * @param int $storeId The store view to send.
     * @return array state and public key.
     */
    public function begin(int $storeId): array
    {
        $keys = $this->signer->keypair();
        $state = bin2hex(random_bytes(16));
        $this->flags->saveFlag(self::PENDING_FLAG, [
            'state' => $state,
            'public' => $keys['public'],
            'secret' => $this->encryptor->encrypt($keys['secret']),
            'store_id' => $storeId,
            'expires' => time() + self::PENDING_SECONDS,
        ]);
        return ['state' => $state, 'public' => $keys['public']];
    }

    /**
     * Back from chooza.io: the state must match the connect we started.
     *
     * @param string $state The state Chooza sent back.
     * @param string $connectionId The connection id.
     * @param bool $verified Whether Chooza could check the domain.
     * @return bool Whether the connection was saved.
     */
    public function complete(string $state, string $connectionId, bool $verified): bool
    {
        $pending = $this->pending();
        if ($pending === null || !hash_equals((string) $pending['state'], $state)) {
            return false;
        }
        $signed = (string) ($pending['signed'] ?? '');
        // The domain check signed for one connection: the one coming back must be that one.
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $connectionId)
            || ($signed !== '' && !hash_equals($signed, $connectionId))
        ) {
            $this->flags->deleteFlag(self::PENDING_FLAG);
            return false;
        }
        // Verified only if this store signed the domain check for this connection.
        $verified = $verified && $signed !== '';
        $this->flags->saveFlag(self::KEYS_FLAG, ['public' => $pending['public'], 'secret' => $pending['secret']]);
        $this->flags->deleteFlag(self::PENDING_FLAG);
        $this->saveState([
            'id' => $connectionId,
            'status' => 'connected',
            'store_id' => (int) $pending['store_id'],
            'verified' => $verified,
            'connected_at' => time(),
            'last_sync_at' => 0,
            'acceptance' => null,
            'error' => '',
        ]);
        return true;
    }

    /**
     * Whether a returned state belongs to the connect in progress.
     *
     * @param string $state The state Chooza sent back.
     * @return bool
     */
    public function isPendingState(string $state): bool
    {
        $pending = $this->pending();
        return $pending !== null && hash_equals((string) $pending['state'], $state);
    }

    /**
     * Forgets a connect in progress.
     *
     * @return void
     */
    public function cancel(): void
    {
        $this->flags->deleteFlag(self::PENDING_FLAG);
    }

    /**
     * The connect in progress, or null (none, or expired).
     *
     * @return array|null
     */
    private function pending(): ?array
    {
        $pending = $this->flags->getFlagData(self::PENDING_FLAG);
        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) <= time() || !isset($pending['state'])) {
            return null;
        }
        return $pending;
    }

    /**
     * Signs Chooza's domain-check challenge.
     *
     * Only during a connect we started (30 minutes, and for one connection only: the first
     * one asked about), or for our own live connection.
     *
     * @param string $connectionId Connection id.
     * @param string $challenge Challenge.
     * @return string|null The signature, or null when there is nothing to sign with.
     */
    public function signChallenge(string $connectionId, string $challenge): ?string
    {
        $secret = null;
        $pending = $this->pending();
        if ($pending !== null) {
            // One connection per attempt: the first one Chooza asks about. Any other id is
            // refused, so nobody else can get this key's signature for their own connection.
            if (!isset($pending['signed'])) {
                $pending['signed'] = $connectionId;
                $this->flags->saveFlag(self::PENDING_FLAG, $pending);
            }
            if (hash_equals((string) $pending['signed'], $connectionId)) {
                $secret = $this->decrypt((string) $pending['secret']);
            }
        }
        if ($secret === null && $this->state()['id'] !== ''
            && hash_equals((string) $this->state()['id'], $connectionId)
        ) {
            $secret = $this->secret();
        }
        return $secret === null ? null : $this->signer->signChallenge($secret, $connectionId, $challenge);
    }

    /**
     * The live connection's secret key (null when missing or unreadable).
     *
     * @return string|null
     */
    private function secret(): ?string
    {
        $keys = $this->flags->getFlagData(self::KEYS_FLAG);
        return is_array($keys) && isset($keys['secret']) ? $this->decrypt((string) $keys['secret']) : null;
    }

    /**
     * A stored key, decrypted (null when the store's crypt key changed).
     *
     * @param string $stored Encrypted value.
     * @return string|null
     */
    private function decrypt(string $stored): ?string
    {
        try {
            $plain = (string) $this->encryptor->decrypt($stored);
        } catch (\Throwable $error) {
            return null;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- checks our own key encoding, not obfuscation.
        $raw = (string) base64_decode($plain, true);
        return strlen($raw) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $plain : null;
    }

    /**
     * Next sequence number, increasing per write.
     *
     * Chooza ignores an older write that arrives late (milliseconds, never below the last one used).
     *
     * @return int
     */
    public function nextSeq(): int
    {
        $last = (int) $this->flags->getFlagData(self::SEQ_FLAG);
        $next = max($last + 1, (int) floor(microtime(true) * 1000));
        $this->flags->saveFlag(self::SEQ_FLAG, $next);
        return $next;
    }

    /**
     * A signed request to Chooza.
     *
     * @param string $method GET or POST.
     * @param string $path Path under /api/extension/v1.
     * @param array|null $body JSON body (POST).
     * @return array ok, code, body, error.
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $state = $this->state();
        $secret = $this->secret();
        if ($state['id'] === '' || $secret === null) {
            $this->needReconnect('missing_key');
            return ['ok' => false, 'code' => 0, 'body' => [], 'error' => 'missing_key'];
        }
        $fullPath = self::API_PATH . $path;
        $raw = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();
        $client = $this->curlFactory->create();
        $client->setTimeout(30);
        $client->setHeaders([
            'Content-Type' => 'application/json',
            'x-chooza-connection' => (string) $state['id'],
            'x-chooza-timestamp' => $timestamp,
            'x-chooza-signature' => $this->signer->signRequest($secret, $method, $fullPath, $timestamp, $raw),
        ]);
        try {
            if ($method === 'GET') {
                $client->get($this->config->apiBase() . $fullPath);
            } else {
                $client->post($this->config->apiBase() . $fullPath, $raw);
            }
        } catch (\Throwable $error) {
            return ['ok' => false, 'code' => 0, 'body' => [], 'error' => 'network'];
        }
        $code = (int) $client->getStatus();
        try {
            $decoded = $this->json->unserialize((string) $client->getBody());
        } catch (\Throwable $error) {
            $decoded = [];
        }
        $decoded = is_array($decoded) ? $decoded : [];
        $error = isset($decoded['error']) ? (string) $decoded['error'] : '';
        if ($code === 401 && in_array($error, self::KEY_ERRORS, true)) {
            $this->needReconnect($error);
        }
        return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => $decoded, 'error' => $error];
    }

    /**
     * Chooza no longer accepts our key (or it's gone): stop syncing and show "Reconnect".
     *
     * @param string $reason Error code.
     * @return void
     */
    public function needReconnect(string $reason): void
    {
        $state = $this->state();
        if ($state['id'] === '') {
            return;
        }
        $state['status'] = 'reconnect';
        $state['error'] = $reason;
        $this->saveState($state);
    }

    /**
     * Forgets the connection and its keys (after a disconnect).
     *
     * @return void
     */
    public function forget(): void
    {
        foreach ([self::STATE_FLAG, self::KEYS_FLAG, self::PENDING_FLAG] as $flag) {
            $this->flags->deleteFlag($flag);
        }
    }
}
