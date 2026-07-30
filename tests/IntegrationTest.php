<?php

declare(strict_types=1);

namespace Graphcomment\Tests;

use Graphcomment\Sdk;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests against a real GraphComment API.
 *
 * Skipped unless the environment provides:
 *   GC_TEST_DIR     e.g. https://dev.graphcomment.com/api  (NEVER production)
 *   GC_TEST_PUBKEY  the test site's SSO public key
 *   GC_TEST_SECRET  the test site's SSO private key
 *
 * These tests create and modify real users on the target site. Created users
 * are cleaned up in tearDown() through deleteUser() (asynchronous server-side).
 */
final class IntegrationTest extends TestCase
{
    private Sdk $sdk;

    /** @var list<string> gc_ids created during the test, deleted in tearDown */
    private array $createdGcIds = [];

    protected function setUp(): void
    {
        $dir = getenv('GC_TEST_DIR');
        $pub = getenv('GC_TEST_PUBKEY');
        $sec = getenv('GC_TEST_SECRET');

        if ($dir === false || $pub === false || $sec === false) {
            $this->markTestSkipped('GC_TEST_DIR / GC_TEST_PUBKEY / GC_TEST_SECRET not set');
        }

        $this->sdk = new Sdk($pub, $sec);
        $this->sdk->setDir($dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdGcIds as $gcId) {
            try {
                $this->sdk->deleteUser($gcId);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }
        $this->createdGcIds = [];
    }

    private function register(string $username, string $email, string $language = 'fr', string $picture = ''): array
    {
        $registered = json_decode($this->sdk->registerUser($username, $email, $language, $picture), true);
        $this->assertIsArray($registered, 'register did not return JSON');
        $this->assertArrayHasKey('gc_id', $registered, 'register: ' . json_encode($registered));
        $this->createdGcIds[] = $registered['gc_id'];

        return $registered;
    }

    public function testRegisterGetLoginRoundTrip(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $email = 'sdk-test-' . $suffix . '@example.com';

        $registered = $this->register('sdk-test-' . $suffix, $email);
        $this->assertArrayHasKey('do_sync', $registered);

        $user = json_decode($this->sdk->getUser($registered['gc_id']), true);
        $this->assertSame($registered['gc_id'], $user['gc_id'] ?? null, 'getUser: ' . json_encode($user));
        $this->assertSame($email, $user['email'] ?? null);

        $login = json_decode($this->sdk->loginUser($registered['gc_id']), true);
        $this->assertArrayHasKey('token', $login, 'login: ' . json_encode($login));
        $this->assertArrayHasKey('refreshToken', $login);
    }

    public function testUtf8UsernameSurvivesSigningAndStorage(): void
    {
        // Covers the signing path with raw UTF-8 bytes (JSON_UNESCAPED_UNICODE):
        // the HMAC is computed over multibyte content and the server must
        // decode the exact same string.
        $suffix = bin2hex(random_bytes(4));
        $username = 'Émilie Dupré 日本 ' . $suffix;

        $registered = $this->register($username, 'sdk-utf8-' . $suffix . '@example.com');

        $user = json_decode($this->sdk->getUser($registered['gc_id']), true);
        $this->assertIsArray($user);
        $this->assertStringContainsString('Émilie Dupré 日本', $user['username'] ?? '', 'getUser: ' . json_encode($user));
    }

    public function testUpdateUserRoundTrip(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $registered = $this->register('sdk-upd-' . $suffix, 'sdk-upd-' . $suffix . '@example.com');

        // picture >= 10 chars: required server-side for the picture update,
        // and >= 5 chars is what gates the email update (known API limitation).
        $updated = json_decode($this->sdk->updateUser(
            $registered['gc_id'],
            'sdk-upd2-' . $suffix,
            'sdk-upd2-' . $suffix . '@example.com',
            'en',
            'https://example.com/avatar.jpg'
        ), true);
        $this->assertSame('updated', $updated['res'] ?? null, 'update: ' . json_encode($updated));
        $this->assertArrayHasKey('do_sync', $updated);

        $user = json_decode($this->sdk->getUser($registered['gc_id']), true);
        $this->assertSame('en', $user['language'] ?? null, 'getUser after update: ' . json_encode($user));
        $this->assertSame('sdk-upd2-' . $suffix . '@example.com', $user['email'] ?? null);
    }

    public function testDeleteUserAcknowledgesRequest(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $registered = $this->register('sdk-del-' . $suffix, 'sdk-del-' . $suffix . '@example.com');

        // Plain-text "ok" body = deletion request registered (asynchronous).
        $this->assertSame('ok', $this->sdk->deleteUser($registered['gc_id']));

        // Already handled — no tearDown double-delete needed.
        $this->createdGcIds = array_values(array_diff($this->createdGcIds, [$registered['gc_id']]));
    }

    public function testWrongSecretIsRejected(): void
    {
        $bad = new Sdk($this->sdk->getGcPublic(), 'wrong-secret');
        $bad->setDir($this->sdk->getDir());

        $body = json_decode($bad->getUser('whatever'), true);

        $this->assertArrayHasKey('err', $body, 'expected an err body, got: ' . json_encode($body));
        $this->assertStringContainsString('sso data you provided is invalid', $body['err']);
    }

    public function testWrongPublicKeyIsRejected(): void
    {
        $bad = new Sdk('nonexistent-public-key', $this->sdk->getGcSecret());
        $bad->setDir($this->sdk->getDir());

        $body = json_decode($bad->getUser('whatever'), true);

        $this->assertSame(410, $body['gcCode'] ?? null, 'expected gcCode 410, got: ' . json_encode($body));
    }

    public function testGetThreadJsonLdReturnsJsonLd(): void
    {
        $body = json_decode($this->sdk->getThreadJsonLdFormat('https://example.com/sdk-jsonld-' . bin2hex(random_bytes(4))), true);

        $this->assertIsArray($body);
        // Standard thread: single JSON-LD object; GraphDebate page: array of documents.
        $doc = array_is_list($body) ? ($body[0] ?? []) : $body;
        $this->assertArrayHasKey('@context', $doc, 'jsonld: ' . json_encode($body));
        $this->assertStringContainsString('schema.org', (string) $doc['@context']);
    }

    public function testCountCommentsReturnsCount(): void
    {
        $body = json_decode($this->sdk->countComments('https://example.com/some-page'), true);

        $this->assertIsArray($body);
        $this->assertArrayHasKey('count', $body);
        $this->assertIsInt($body['count']);
    }

    public function testExportLoopContract(): void
    {
        $batch = json_decode($this->sdk->exportComments(), true);

        $this->assertIsArray($batch);
        $this->assertArrayHasKey('comments', $batch);
        $this->assertLessThanOrEqual(50, count($batch['comments']));

        $ids = array_column($batch['comments'], '_id');
        if ($ids === []) {
            $this->assertSame('[]', $this->sdk->exportConfirmComments($ids));

            return;
        }

        $confirmed = json_decode($this->sdk->exportConfirmComments($ids), true);
        $this->assertIsArray($confirmed);
        $this->assertCount(count($ids), $confirmed);
        foreach ($confirmed as $row) {
            $this->assertContains($row['result'], ['ok', 'ko']);
        }
    }
}
