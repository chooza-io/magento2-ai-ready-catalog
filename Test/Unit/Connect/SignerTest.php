<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit\Connect;

use Chooza\AiReadyCatalog\Model\Connect\Signer;
use PHPUnit\Framework\TestCase;

/**
 * Connect signatures: raw Ed25519 in base64, over the strings Chooza verifies. The
 * TypeScript side verifies this module's signatures too (Test/Fixtures/sign-fixture.php).
 */
class SignerTest extends TestCase
{
    public function testKeysAreRawEd25519InBase64AsChoozaExpects(): void
    {
        $keys = (new Signer())->keypair();
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]{43}=$#', $keys['public']);
        $this->assertSame(64, strlen((string) base64_decode($keys['secret'], true)));
    }

    public function testTheCanonicalStringHashesTheRawBody(): void
    {
        $signer = new Signer();
        $this->assertSame(
            "POST\n/api/extension/v1/products\n1700000000\n" . hash('sha256', '{"a":1}'),
            $signer->canonical('post', '/api/extension/v1/products', '1700000000', '{"a":1}')
        );
        $this->assertSame(
            "GET\n/p\n1\ne3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
            $signer->canonical('GET', '/p', '1', '')
        );
    }

    public function testRequestAndChallengeSignaturesVerifyWithThePublicKey(): void
    {
        $signer = new Signer();
        $keys = $signer->keypair();
        $public = (string) base64_decode($keys['public'], true);
        $signature = (string) base64_decode($signer->signRequest($keys['secret'], 'POST', '/x', '5', 'body'), true);
        $this->assertTrue(
            sodium_crypto_sign_verify_detached($signature, $signer->canonical('POST', '/x', '5', 'body'), $public)
        );
        $challenge = (string) base64_decode($signer->signChallenge($keys['secret'], 'id-1', 'abc'), true);
        $this->assertTrue(sodium_crypto_sign_verify_detached($challenge, "chooza-verify\nid-1\nabc", $public));
    }

    public function testABrokenSecretKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Signer())->signChallenge('not a key', 'id-1', 'abc');
    }
}
