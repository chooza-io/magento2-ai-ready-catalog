<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Connect;

/**
 * Ed25519 keys and signatures for Connect to Chooza (libsodium).
 *
 * Chooza keeps only the public key. Every request is signed over
 * METHOD \n PATH \n TIMESTAMP \n hex(sha256(body)), and the domain check over
 * "chooza-verify" \n connection id \n challenge: the same strings Chooza verifies, and the
 * same as the WooCommerce plugin. Storing the secret key (encrypted with Magento's
 * EncryptorInterface) is State's job. Plain PHP, so it is unit-tested on its own.
 */
class Signer
{
    /**
     * A new key pair, base64 (public: 32 bytes; secret: 64 bytes).
     *
     * @return array public and secret, base64.
     */
    public function keypair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        return [
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
    }

    /**
     * The string a request signature covers.
     *
     * @param string $method HTTP method.
     * @param string $path URL path, e.g. /api/extension/v1/products.
     * @param string $timestamp Unix seconds.
     * @param string $body Raw body ('' when none).
     * @return string
     */
    public function canonical(string $method, string $path, string $timestamp, string $body): string
    {
        return strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $body);
    }

    /**
     * Signs a request.
     *
     * @param string $secret Secret key, base64.
     * @param string $method HTTP method.
     * @param string $path URL path.
     * @param string $timestamp Unix seconds.
     * @param string $body Raw body.
     * @return string Signature, base64.
     */
    public function signRequest(string $secret, string $method, string $path, string $timestamp, string $body): string
    {
        return $this->sign($secret, $this->canonical($method, $path, $timestamp, $body));
    }

    /**
     * Signs Chooza's domain-check challenge.
     *
     * @param string $secret Secret key, base64.
     * @param string $connectionId Connection id.
     * @param string $challenge Challenge.
     * @return string Signature, base64.
     */
    public function signChallenge(string $secret, string $connectionId, string $challenge): string
    {
        return $this->sign($secret, "chooza-verify\n" . $connectionId . "\n" . $challenge);
    }

    /**
     * Detached Ed25519 signature, base64.
     *
     * @param string $secret Secret key, base64.
     * @param string $message Message.
     * @return string
     */
    private function sign(string $secret, string $message): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes our own key encoding, not obfuscation.
        $key = base64_decode($secret, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Not an Ed25519 secret key.');
        }
        return base64_encode(sodium_crypto_sign_detached($message, $key));
    }
}
