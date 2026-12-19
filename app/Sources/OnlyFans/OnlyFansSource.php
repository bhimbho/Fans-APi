<?php

namespace App\Sources\OnlyFans;

use App\Contracts\ProfileSource;
use App\Contracts\RequestSigner;
use App\Data\FetchResponse;
use App\Parsing\ProfileResponseParser;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Fetches a public profile from the real OnlyFans API as a signed guest
 * request (user-id 0), the way the step 2 spike did (evidence/live-fetch.md).
 *
 * Adapter rules:
 *  - The body is streamed and never read past the parser's cap (+1 byte, so
 *    the parser still sees "too large"). A huge body can't exhaust a worker.
 *  - The API has no revision: the fetch time in ms is the observed revision.
 *  - The API answers a rejected signature with 400 "Something went wrong".
 *    That means stale signing rules or session, not a bad profile, so it is
 *    reported as 401 and the account is paused instead of the profile failing.
 *  - Only allow-listed headers leave this class (no Set-Cookie).
 */
final class OnlyFansSource implements ProfileSource
{
    private const int CHUNK_BYTES = 64 * 1024;

    private string $xBc;

    /** @var Closure(): int */
    private Closure $nowMs;

    /**
     * @param  string|null  $cookie  Session cookie header; guests don't need one.
     * @param  string|null  $xBc  Browser fingerprint header; made up once per instance when not set.
     * @param  (Closure(): int)|null  $nowMs  Current time in ms; injectable for tests.
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly RequestSigner $signer,
        private readonly string $baseUrl,
        private readonly string $userAgent,
        private readonly float $timeout,
        private readonly float $connectTimeout,
        private readonly ?string $cookie = null,
        ?string $xBc = null,
        ?Closure $nowMs = null,
    ) {
        $this->xBc = $xBc ?: sha1(random_bytes(16));
        $this->nowMs = $nowMs ?? fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function fetch(string $username): FetchResponse
    {
        $path = '/api2/v2/users/'.rawurlencode($username);
        $headers = [
            ...$this->signer->sign($path)->toArray(),
            'x-bc' => $this->xBc,
            'User-Agent' => $this->userAgent,
            'Accept' => 'application/json, text/plain, */*',
        ];
        if ($this->cookie !== null && $this->cookie !== '') {
            $headers['Cookie'] = $this->cookie;
        }

        $observedRevision = ($this->nowMs)();
        $started = hrtime(true);

        $response = $this->http
            ->withHeaders($headers)
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withOptions(['stream' => true])
            ->get(rtrim($this->baseUrl, '/').$path);

        $body = $this->readCapped($response->toPsrResponse()->getBody());
        $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);

        $kept = [];
        foreach (FetchResponse::KEPT_HEADERS as $name) {
            $value = $response->header($name);
            if ($value !== '') {
                $kept[$name] = $value;
            }
        }

        $status = $this->isRejectedSignature($response->status(), $body) ? 401 : $response->status();

        return new FetchResponse($status, $body, $durationMs, $kept, $observedRevision);
    }

    /**
     * Reads at most the parser's cap + 1 byte. The body is streamed, so the
     * connection can still fail here, after the request "succeeded": that is a
     * transport failure like any other (ConnectionException → timeout policy,
     * attempt recorded). The stream is always closed.
     */
    private function readCapped(StreamInterface $stream): string
    {
        $limit = ProfileResponseParser::MAX_BODY_BYTES + 1;
        $body = '';

        try {
            while (! $stream->eof() && strlen($body) < $limit) {
                $chunk = $stream->read(min(self::CHUNK_BYTES, $limit - strlen($body)));
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
        } catch (RuntimeException $e) {
            throw new ConnectionException('reading the response body failed: '.$e->getMessage(), 0, $e);
        } finally {
            $stream->close();
        }

        return $body;
    }

    private function isRejectedSignature(int $status, string $body): bool
    {
        if ($status !== 400) {
            return false;
        }

        $error = json_decode($body, true)['error'] ?? null;

        return is_array($error)
            && ($error['code'] ?? null) === 0
            && is_string($error['message'] ?? null)
            && str_starts_with($error['message'], 'Something went wrong');
    }
}
