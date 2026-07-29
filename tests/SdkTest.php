<?php

declare(strict_types=1);

namespace Graphcomment\Tests;

use Graphcomment\Sdk;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class SdkTest extends TestCase
{
    public function testDefaultBaseUrlIsProductionApiHost(): void
    {
        $sdk = new Sdk('pub', 'sec');

        $this->assertSame('https://api.graphcomment.com/api', $sdk->getDir());
    }

    public function testSetDirOverridesBaseUrl(): void
    {
        $sdk = new Sdk('pub', 'sec');
        $sdk->setDir('https://dev.graphcomment.com/api');

        $this->assertSame('https://dev.graphcomment.com/api', $sdk->getDir());
    }

    public function testAccessors(): void
    {
        $sdk = new Sdk('pub', 'sec');
        $sdk->setGcPublic('pub2');
        $sdk->setGcSecret('sec2');

        $this->assertSame('pub2', $sdk->getGcPublic());
        $this->assertSame('sec2', $sdk->getGcSecret());
    }

    public function testBuiltUrlContainsPathPubkeyAndEncodedKey(): void
    {
        $sdk = new Sdk('my-public-key', 'my-secret');
        $url = $this->buildUrl($sdk, '/pub/sso/getUser', ['gc_id' => 'abc123']);

        $this->assertStringStartsWith(
            'https://api.graphcomment.com/api/pub/sso/getUser/pubkey/my-public-key?key=',
            $url
        );
        // The ssoData contains two separator spaces: they must be
        // percent-encoded, never raw.
        $this->assertStringNotContainsString(' ', $url);
        $this->assertSame(2, substr_count($url, '%20'));
    }

    public function testBuiltUrlPercentEncodesPlusInBase64Payload(): void
    {
        // Find a payload whose base64 encoding contains '+': sent raw, the
        // server's query parser would decode it as a space and break the
        // signature (historical intermittent 403 of the 2.x SDK).
        $sdk = new Sdk('pub', 'sec');
        $method = new ReflectionMethod(Sdk::class, 'generateSsoData');

        // '+' (sextet 62) only appears when a byte at offset ≡ 2 (mod 3) has
        // its low 6 bits equal to 111110 — for ASCII payloads that means '>'
        // (0x3E) or '~' (0x7E). Shift '~' through every offset to guarantee it.
        $payload = null;
        for ($i = 0; $i < 16; $i++) {
            $candidate = ['gc_id' => str_repeat('a', $i) . '~~~'];
            [$message] = explode(' ', $method->invoke($sdk, $candidate));
            if (str_contains($message, '+')) {
                $payload = $candidate;
                break;
            }
        }
        $this->assertNotNull($payload, 'no base64 payload with "+" found');

        $url = $this->buildUrl($sdk, '/pub/sso/getUser', $payload);

        $this->assertStringNotContainsString('+', explode('?key=', $url)[1]);
        $this->assertStringContainsString('%2B', $url);
    }

    public function testExportConfirmCommentsShortCircuitsOnEmptyArray(): void
    {
        // The API never answers an empty confirmation (the request would hang
        // until the client timeout): the SDK must not call it at all. An
        // unresolvable host guarantees the test fails loudly if it does.
        $sdk = new Sdk('pub', 'sec');
        $sdk->setDir('http://gc-sdk-test.invalid/api');

        $start = microtime(true);
        $result = $sdk->exportConfirmComments([]);

        $this->assertSame('[]', $result);
        $this->assertLessThan(1.0, microtime(true) - $start);
    }

    private function buildUrl(Sdk $sdk, string $path, array|string $data): string
    {
        $method = new ReflectionMethod(Sdk::class, 'buildUrl');

        return $method->invoke($sdk, $path, $data);
    }
}
