<?php

declare(strict_types=1);

namespace Graphcomment\Tests;

use Graphcomment\Sdk;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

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
        // The API answers "[]" to an empty confirmation, but the SDK must not
        // call it at all. An unresolvable host guarantees the test fails
        // loudly if it does.
        $sdk = new Sdk('pub', 'sec');
        $sdk->setDir('https://gc-sdk-test.invalid/api');

        $start = microtime(true);
        $result = $sdk->exportConfirmComments([]);

        $this->assertSame('[]', $result);
        $this->assertLessThan(1.0, microtime(true) - $start);
    }

    // ── Durcissement v3.1.0 : le jeton signé est un credential (~3 min) qui
    // voyage dans l'URL. Il ne doit ni partir en clair, ni suivre une
    // redirection, ni finir dans un message d'erreur (donc dans les logs).

    /**
     * @dataProvider nonHttpsBaseUrls
     */
    public function testSetDirRejectsNonHttpsBaseUrl(string $dir): void
    {
        $sdk = new Sdk('pub', 'sec');

        $this->expectException(\InvalidArgumentException::class);
        $sdk->setDir($dir);
    }

    public static function nonHttpsBaseUrls(): array
    {
        return [
            'plain http' => ['http://api.graphcomment.com/api'],
            'uppercase scheme' => ['HTTP://api.graphcomment.com/api'],
            'scheme-less' => ['api.graphcomment.com/api'],
        ];
    }

    public function testSetDirAcceptsHttpsWhateverTheCaseAndNormalisesIt(): void
    {
        $sdk = new Sdk('pub', 'sec');
        $sdk->setDir('HTTPS://dev.graphcomment.com/api/');

        $this->assertSame('https://dev.graphcomment.com/api', $sdk->getDir());
    }

    public function testConnectionFailureMessageDoesNotLeakTheSignedToken(): void
    {
        $sdk = new Sdk('pub', 'my-private-key');
        $sdk->setDir('https://gc-sdk-test.invalid/api');

        try {
            $sdk->getUser('gc_probe');
            $this->fail('an unresolvable host must throw');
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            // Le message est ce que les intégrateurs journalisent.
            $this->assertStringContainsString('key=REDACTED', $e->getMessage());
            $this->assertStringNotContainsString('key=eyJ', $e->getMessage());
            // La requête portée par l'exception est aussi assainie.
            $this->assertStringNotContainsString('key=eyJ', (string) $e->getRequest()->getUri());
            // Et aucune exception chaînée ne réintroduit le message d'origine.
            $this->assertNull($e->getPrevious());
            // L'hôte et le chemin restent lisibles pour le diagnostic.
            $this->assertStringContainsString('/pub/sso/getUser/pubkey/pub', (string) $e->getRequest()->getUri());

            // Le contexte du handler recopie curl_getinfo() (`url`,
            // `redirect_url`) : c'est la surface qu'exposent print_r($e) et
            // serialize($e), et celle vers laquelle la rédaction du message
            // pousse justement le développeur en quête de diagnostic.
            foreach ($e->getHandlerContext() as $value) {
                if (is_string($value)) {
                    $this->assertStringNotContainsString('key=eyJ', $value);
                }
            }
            $this->assertStringNotContainsString('key=eyJ', print_r($e, true));
            $this->assertStringNotContainsString('key=eyJ', serialize($e));
        }
    }

    /**
     * @dataProvider unparsableBaseUrls
     */
    public function testSetDirRejectsUnparsableBaseUrl(string $dir): void
    {
        // Sans ce contrôle, l'URL non parsable ressort plus tard en
        // MalformedUriException portant l'URL signée entière — hors du
        // périmètre de rédaction, et hors du contrat @throws GuzzleException.
        $sdk = new Sdk('pub', 'sec');

        $this->expectException(\InvalidArgumentException::class);
        $sdk->setDir($dir);
    }

    public static function unparsableBaseUrls(): array
    {
        return [
            'port non numérique' => ['https://host:notaport/api'],
            'autorité malformée' => ['https://///api'],
        ];
    }

    public function testSetDirDoesNotEchoTheRejectedValueBack(): void
    {
        // Une base URL peut porter des identifiants (userinfo) : le message
        // d'erreur ne doit pas les réafficher.
        $sdk = new Sdk('pub', 'sec');

        try {
            $sdk->setDir('http://user:s3cr3t@api.graphcomment.com/api');
            $this->fail('a non-https base URL must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    public function testSetDirRejectsCredentialsInTheBaseUrl(): void
    {
        // Même doctrine que pour le jeton : ces identifiants survivraient dans
        // la requête et le contexte portés par une exception (donc dans un
        // print_r), et l'API n'en demande aucun.
        $sdk = new Sdk('pub', 'sec');

        try {
            $sdk->setDir('https://user:s3cr3t@api.graphcomment.com/api');
            $this->fail('credentials in the base URL must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
            $this->assertSame('https://api.graphcomment.com/api', $sdk->getDir(), 'la base URL par défaut reste intacte');
        }
    }

    public function testRedirectIsNotFollowed(): void
    {
        // Une redirection transmettrait la query string — donc le jeton — à
        // l'hôte cible, y compris sur un saut https -> http. Le SDK doit
        // rendre la 302 telle quelle plutôt que de la suivre.
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://elsewhere.example/'], 'NOT-FOLLOWED'),
            new Response(200, [], 'FOLLOWED'),
        ]);

        $sdk = new Sdk('pub', 'sec');
        $client = new ReflectionProperty(Sdk::class, 'client');
        $client->setAccessible(true);
        $client->setValue($sdk, new Client(['handler' => HandlerStack::create($mock)]));

        $this->assertSame('NOT-FOLLOWED', $sdk->getUser('gc_probe'));
        // La 2e réponse n'a pas été consommée : aucun second saut n'a eu lieu.
        $this->assertCount(1, $mock);
    }

    private function buildUrl(Sdk $sdk, string $path, array|string $data): string
    {
        $method = new ReflectionMethod(Sdk::class, 'buildUrl');

        return $method->invoke($sdk, $path, $data);
    }
}
