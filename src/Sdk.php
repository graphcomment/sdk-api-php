<?php

declare(strict_types=1);

/**
 * GraphComment API PHP SDK — server-to-server wrapper.
 *
 * @copyright Semiologic
 * @license MIT
 */

namespace Graphcomment;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;

class Sdk
{
    private string $gcPublic;

    private string $gcSecret;

    private string $dir = 'https://api.graphcomment.com/api';

    private ?Client $client = null;

    public function __construct(string $GC_PUBLIC, string $GC_SECRET)
    {
        $this->setGcPublic($GC_PUBLIC);
        $this->setGcSecret($GC_SECRET);
    }

    public function getGcPublic(): string
    {
        return $this->gcPublic;
    }

    public function setGcPublic(string $gcPublic): void
    {
        $this->gcPublic = $gcPublic;
    }

    public function getGcSecret(): string
    {
        return $this->gcSecret;
    }

    public function setGcSecret(string $gcSecret): void
    {
        $this->gcSecret = $gcSecret;
    }

    public function getDir(): string
    {
        return $this->dir;
    }

    /**
     * Override the API base URL (e.g. to target a test environment).
     *
     * HTTPS is required: the signed token travels in the query string, so a
     * plain-http call would put a valid credential on the wire in clear text.
     *
     * @throws \InvalidArgumentException if $dir is not a valid https:// URL
     */
    public function setDir(string $dir): void
    {
        try {
            // Parsed here, not at call time: an unparsable base URL would
            // otherwise surface later as a MalformedUriException carrying the
            // full signed URL — outside the redaction below.
            $uri = new Uri(rtrim($dir, '/'));
        } catch (\InvalidArgumentException) {
            // The rejected value is deliberately not echoed back: a base URL
            // may carry userinfo credentials.
            throw new \InvalidArgumentException('The GraphComment API base URL is not a valid URL.');
        }

        if (strtolower($uri->getScheme()) !== 'https') {
            throw new \InvalidArgumentException(
                'The GraphComment API base URL must use HTTPS: the signed token travels in the URL '
                . 'and would otherwise be sent in clear text.'
            );
        }

        if ($uri->getUserInfo() !== '') {
            // The API never asks for URL credentials, and they would survive
            // in the request and handler context carried by an exception —
            // i.e. in print_r($e). Same doctrine as the token itself.
            throw new \InvalidArgumentException('The GraphComment API base URL must not carry credentials.');
        }

        $this->dir = (string) $uri;
    }

    /**
     * Register a user on GraphComment.
     *
     * @param string $username required, unique per site
     * @param string $email    required, unique (stored lowercased)
     * @param string $language optional, ISO 639-1 code (2 letters), default "en"
     * @param string $picture  optional, full URL only
     *
     * @return string JSON body: {"gc_id": "...", "do_sync": <timestamp>}.
     *                The stored username may differ from the requested one
     *                (uniqueness suffixing). Validation errors come back with
     *                HTTP 409 and an error body.
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function registerUser(string $username, string $email, string $language = 'en', string $picture = ''): string
    {
        return $this->request('POST', '/pub/sso/registerUser', [
            'username' => $username,
            'email' => $email,
            'language' => $language,
            'picture' => $picture,
        ]);
    }

    /**
     * Authenticate a user and get GraphComment JWT tokens.
     *
     * @return string JSON body: {"token": "...", "refreshToken": "..."} —
     *                or a 404 error body if the gc_id is unknown.
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function loginUser(string $gc_id): string
    {
        return $this->request('POST', '/pub/sso/loginUser', ['gc_id' => $gc_id]);
    }

    /**
     * Get the information stored on GraphComment for a user.
     *
     * @return string JSON body: {"gc_id", "username", "email", "language",
     *                "picture", "do_sync"}. Note: if the stored picture is an
     *                absolute URL (the case when it was set through
     *                registerUser/updateUser), the API returns picture as an
     *                empty string.
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function getUser(string $gc_id): string
    {
        return $this->request('GET', '/pub/sso/getUser', ['gc_id' => $gc_id]);
    }

    /**
     * Update a user's information on GraphComment.
     *
     * Always provide all five fields: the server compares each field with the
     * stored profile and only applies what changed. Known API limitation: the
     * picture is only updated when its value is at least 10 characters long.
     *
     * @return string JSON body: {"gc_id", "do_sync", "res": "updated"} or
     *                {"gc_id", "res": "nothing updated"}.
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function updateUser(string $gc_id, string $username, string $email, string $language, string $picture): string
    {
        return $this->request('PUT', '/pub/sso/updateUser', [
            'gc_id' => $gc_id,
            'username' => $username,
            'email' => $email,
            'language' => $language,
            'picture' => $picture,
        ]);
    }

    /**
     * Request the deletion of a user's profile on this site.
     *
     * The deletion is asynchronous: the API answers with the plain-text body
     * "ok" (not JSON) as soon as the request is queued — it means "deletion
     * request registered", not "deleted". An unknown gc_id yields an HTTP 500
     * error body.
     *
     * @return string plain-text body "ok", or an error body
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function deleteUser(string $gc_id): string
    {
        return $this->request('DELETE', '/pub/sso/deleteProfileByGcId', ['gc_id' => $gc_id]);
    }

    /**
     * Get the number of comments of a thread.
     *
     * @param string $url full URL of the page (required)
     * @param string $uid unique id of the thread (optional)
     *
     * @return string JSON body: {"count": <number>}. An unknown thread comes
     *                back as {"count": 0}. As of the July 2026 API update, a
     *                server-side failure answers HTTP 500 with the body
     *                {"err": "internal_error"}, and a call without a usable
     *                page identifier (empty $url and no $uid) answers HTTP 400
     *                with {"err": "missing_parameter"} (earlier deployments
     *                answered {"count": 0} in every failure case). This client
     *                does not throw on HTTP error statuses — check for the
     *                "err" key.
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function countComments(string $url, string $uid = ''): string
    {
        return $this->request('GET', '/pub/sso/numberOfComments', [
            'url' => $url,
            'uid' => $uid,
        ]);
    }

    /**
     * Get the JSON-LD (schema.org) markup of a thread, for server-side SEO
     * rendering.
     *
     * Response shape: a single NewsArticle object (with the thread's comments
     * nested under "comment") for a standard comment thread; an array of
     * documents (QAPage or DiscussionForumPosting, followed by a
     * BreadcrumbList) for a GraphDebate page. This call has no read side
     * effects (it does not count a view in your audience statistics).
     *
     * Requires the GraphComment API as of July 2026: earlier server versions
     * answered with the raw thread object instead of JSON-LD on this
     * transport.
     *
     * @param string $url    full URL of the page (required)
     * @param string $uid    unique id of the thread (optional)
     * @param string $pageId page id of the thread (optional, GraphDebate —
     *                       integer Page id as a string; unknown ids are
     *                       silently ignored)
     *
     * @return string JSON body: JSON-LD document (object) or array of documents
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function getThreadJsonLdFormat(string $url, string $uid = '', string $pageId = ''): string
    {
        return $this->request('GET', '/pub/sso/thread-jsonld', [
            'url' => $url,
            'uid' => $uid,
            'page_id' => $pageId,
        ]);
    }

    /**
     * Export the site's comments, batch by batch.
     *
     * Each call returns at most 50 comments (20 root comments + 30 replies).
     * Loop: call exportComments(), import the batch into your system, confirm
     * it with exportConfirmComments() (confirmation is what moves the export
     * cursor forward), and repeat until the returned list is empty.
     *
     * As of the July 2026 API update, an empty list reliably means "no data
     * left": a server-side failure answers HTTP 500 with the body
     * {"err": "internal_error"} (earlier deployments answered
     * {"comments": []} with HTTP 200 on failure too). This client does not
     * throw on HTTP error statuses — treat a body without a "comments" key as
     * an error. The endpoint also adds an artificial ~300 ms latency per call.
     *
     * @return string JSON body: {"comments": [ ... ]}
     *
     * @throws GuzzleException on network failure
     */
    public function exportComments(): string
    {
        return $this->request('GET', '/pub/export-comments', 'key');
    }

    /**
     * Confirm the import of a batch of exported comments.
     *
     * @param array $commentIds the "_id" values of the comments you imported
     *
     * @return string JSON body: [{"_id": "...", "result": "ok"|"ko", ...}].
     *                An empty $commentIds array returns "[]" immediately
     *                without any HTTP call (the API answers "[]" to an empty
     *                confirmation since the July 2026 update; the local
     *                short-circuit just spares a useless round-trip).
     *
     * @throws GuzzleException on network failure
     * @throws \JsonException  if the payload is not valid UTF-8
     */
    public function exportConfirmComments(array $commentIds): string
    {
        // Re-index: a non-list array (e.g. filtered) would be JSON-encoded as
        // an object, which the API treats as an empty confirmation ("[]") —
        // the ids it contains would be silently ignored.
        $commentIds = array_values($commentIds);

        if ($commentIds === []) {
            return '[]';
        }

        return $this->request('POST', '/pub/export-comments', $commentIds);
    }

    /**
     * Perform a signed API call and return the raw response body.
     *
     * The body is returned whatever the HTTP status: error bodies carry an
     * "err" or "gcCode" field (see README, "Error handling").
     */
    private function request(string $method, string $path, array|string $data): string
    {
        try {
            $res = $this->httpClient()->request($method, $this->buildUrl($path, $data), [
                'http_errors' => false,
                'timeout' => 5,
                // Never follow redirects: the signed token lives in the query
                // string, so a redirect would hand a valid credential to the
                // target host (and an https->http hop would put it in clear
                // text). Guzzle's credential protection only covers the
                // Authorization *header*, which does not apply here.
                'allow_redirects' => false,
            ]);
        } catch (ConnectException $e) {
            throw new ConnectException(
                self::redact($e->getMessage()),
                self::redactRequest($e->getRequest()),
                null, // never chain: the original message carries the token
                self::redactContext($e->getHandlerContext())
            );
        } catch (RequestException $e) {
            throw new RequestException(
                self::redact($e->getMessage()),
                self::redactRequest($e->getRequest()),
                $e->getResponse(),
                null, // idem
                self::redactContext($e->getHandlerContext())
            );
        }

        return (string) $res->getBody();
    }

    /**
     * Strip the signed token from a message about to be surfaced (and, in
     * practice, logged) by the caller. Guzzle builds its exception messages
     * from the full URI, which carries `?key=<ssoData>` — a credential valid
     * for about 3 minutes.
     */
    private static function redact(string $message): string
    {
        // Lookbehind plutôt que `(^|[?&])` : couvre aussi une query string nue
        // (Uri::getQuery() ne porte pas le `?`) et un `key=` précédé d'un
        // espace ou d'un retour à la ligne, sans toucher `apikey=`/`monkey=`.
        // Marqueur sans caractère spécial : `Uri::withQuery()` le
        // percent-encoderait, et le README ne correspondrait plus.
        return (string) preg_replace('/(?<![A-Za-z0-9_])(key=)[^\s&]+/i', '${1}REDACTED', $message);
    }

    /**
     * Same redaction on the handler context. Guzzle copies `curl_getinfo()`
     * into it, which carries `url` and `redirect_url` — i.e. the token, in
     * clear, on a surface that `print_r($e)` and `serialize($e)` expose.
     * Redacting every string value covers those keys without enumerating the
     * cURL API.
     *
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private static function redactContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = self::redact($value);
            }
        }

        return $context;
    }

    /**
     * Same redaction on the request carried by the exception: `getRequest()`
     * is a debugging aid and stays fully useful without the token (method,
     * host and path are preserved).
     */
    private static function redactRequest(RequestInterface $request): RequestInterface
    {
        $uri = $request->getUri();

        return $request->withUri($uri->withQuery(self::redact($uri->getQuery())));
    }

    /**
     * Build a signed URL: <dir><path>/pubkey/<public key>?key=<ssoData>.
     *
     * The ssoData is percent-encoded: it contains spaces, and its base64 part
     * may contain "+" which would otherwise be decoded as a space by the
     * server (historical cause of intermittent 403).
     */
    private function buildUrl(string $path, array|string $data): string
    {
        return $this->getDir() . $path . '/pubkey/' . $this->getGcPublic()
            . '?key=' . rawurlencode($this->generateSsoData($data));
    }

    /**
     * Generate the signed ssoData token:
     * base64(json) + ' ' + hex(HMAC-SHA1(message + ' ' + timestamp, secret)) + ' ' + timestamp
     *
     * The signature is valid for about 3 minutes (URL transport).
     *
     * @throws \JsonException if $data cannot be encoded (e.g. non-UTF-8 input)
     */
    private function generateSsoData(array|string $data): string
    {
        $message = base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $timestamp = time();
        $signature = hash_hmac('sha1', $message . ' ' . $timestamp, $this->getGcSecret());

        return $message . ' ' . $signature . ' ' . $timestamp;
    }

    private function httpClient(): Client
    {
        return $this->client ??= new Client();
    }
}
