<?php

declare(strict_types=1);

namespace Graphcomment\Tests;

use Graphcomment\Sdk;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Contract tests for the signed ssoData token (server contract C1):
 * base64(json) + ' ' + hex(HMAC-SHA1(message + ' ' + timestamp, secret)) + ' ' + timestamp
 */
final class SsoDataTest extends TestCase
{
    private const SECRET = 'unit-test-secret-key';

    private function generate(array|string $data): string
    {
        $sdk = new Sdk('unit-test-public-key', self::SECRET);
        $method = new ReflectionMethod(Sdk::class, 'generateSsoData');

        return $method->invoke($sdk, $data);
    }

    public function testTokenHasThreeSpaceSeparatedParts(): void
    {
        $parts = explode(' ', $this->generate(['gc_id' => 'abc123']));

        $this->assertCount(3, $parts);
    }

    public function testMessageIsBase64OfJsonAndRoundTripsUtf8(): void
    {
        $payload = ['username' => 'Émilie Dupré 日本', 'email' => 'emilie@example.com'];
        [$message] = explode(' ', $this->generate($payload));

        $decoded = json_decode(base64_decode($message, true), true);

        $this->assertSame($payload, $decoded);
    }

    public function testSignatureIsHexHmacSha1OfMessageAndTimestamp(): void
    {
        [$message, $signature, $timestamp] = explode(' ', $this->generate(['gc_id' => 'abc123']));

        $this->assertSame(hash_hmac('sha1', $message . ' ' . $timestamp, self::SECRET), $signature);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $signature);
    }

    public function testTimestampIsCurrentUnixTime(): void
    {
        [, , $timestamp] = explode(' ', $this->generate(['gc_id' => 'abc123']));

        $this->assertEqualsWithDelta(time(), (int) $timestamp, 5);
    }

    public function testStringPayloadIsSupported(): void
    {
        // exportComments() signs the literal string payload 'key'.
        [$message] = explode(' ', $this->generate('key'));

        $this->assertSame('key', json_decode(base64_decode($message, true)));
    }

    public function testNonUtf8PayloadThrowsInsteadOfSigningGarbage(): void
    {
        // A latin1 string (e.g. read from a latin1 MySQL) must not produce a
        // silently-empty token — same failure class as the sso examples repo.
        $this->expectException(\JsonException::class);

        $this->generate(['username' => "\xC9milie"]);
    }
}
