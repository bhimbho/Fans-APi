<?php

namespace Tests\Feature\Sources;

use App\Contracts\RequestSigner;
use App\Data\SignedHeaders;
use App\Exceptions\Upstream\MalformedResponse;
use App\Parsing\ProfileResponseParser;
use App\Sources\OnlyFans\OnlyFansSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OnlyFansSourceTest extends TestCase
{
    private const int NOW_MS = 1_797_000_000_123;

    /** @var list<string> paths the fake signer was asked to sign */
    private array $signedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function source(?string $cookie = null, ?string $xBc = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678'): OnlyFansSource
    {
        $signer = new class($this->signedPaths) implements RequestSigner
        {
            public function __construct(private array &$paths) {}

            public function sign(string $path, string $userId = '0'): SignedHeaders
            {
                $this->paths[] = $path;

                return new SignedHeaders('test-app-token', "53760:hash-of-{$path}:abc:69d3f4a1", '1797000000000', $userId);
            }
        };

        return new OnlyFansSource(
            http: $this->app->make(HttpFactory::class),
            signer: $signer,
            baseUrl: 'https://onlyfans.test',
            userAgent: 'TestAgent/1.0',
            timeout: 5,
            connectTimeout: 2,
            cookie: $cookie,
            xBc: $xBc,
            nowMs: fn () => self::NOW_MS,
        );
    }

    #[Test]
    public function it_sends_a_signed_guest_request_for_the_profile(): void
    {
        Http::fake(['*' => Http::response($this->upstreamFixture('onlyfans_profile'))]);

        $this->source()->fetch('madison420ivy');

        $this->assertSame(['/api2/v2/users/madison420ivy'], $this->signedPaths, 'the signed path is the path sent');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://onlyfans.test/api2/v2/users/madison420ivy'
            && $request->method() === 'GET'
            && $request->header('app-token') === ['test-app-token']
            && $request->header('sign') === ['53760:hash-of-/api2/v2/users/madison420ivy:abc:69d3f4a1']
            && $request->header('time') === ['1797000000000']
            && $request->header('user-id') === ['0']
            && $request->header('x-bc') === ['a1b2c3d4e5f60718293a4b5c6d7e8f9012345678']
            && $request->header('User-Agent') === ['TestAgent/1.0']
            && str_contains($request->header('Accept')[0], 'application/json')
            && ! $request->hasHeader('Cookie'));
    }

    #[Test]
    public function the_username_is_encoded_in_the_path_it_signs(): void
    {
        Http::fake(['*' => Http::response('{}')]);

        $this->source()->fetch('a/b');

        $this->assertSame(['/api2/v2/users/a%2Fb'], $this->signedPaths);
    }

    #[Test]
    public function without_a_configured_x_bc_it_makes_up_one_and_keeps_it(): void
    {
        Http::fake(['*' => fn () => Http::response('{}')]); // a fresh response (and body stream) per request
        $source = $this->source(xBc: null);

        $source->fetch('one');
        $source->fetch('two');

        $values = Http::recorded()->map(fn ($pair) => $pair[0]->header('x-bc')[0])->unique()->values();
        $this->assertCount(1, $values, 'one browser fingerprint per worker, like a real browser');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $values[0]);
    }

    #[Test]
    public function the_session_cookie_is_sent_when_configured(): void
    {
        Http::fake(['*' => Http::response('{}')]);

        $this->source(cookie: 'sess=abc123; auth_id=0')->fetch('madison420ivy');

        Http::assertSent(fn (Request $request) => $request->header('Cookie') === ['sess=abc123; auth_id=0']);
    }

    #[Test]
    public function it_returns_the_response_with_an_observed_revision_and_only_safe_headers(): void
    {
        Http::fake(['*' => Http::response($this->upstreamFixture('onlyfans_profile'), 200, [
            'Content-Type' => 'application/json', 'Set-Cookie' => 'sess=secret', 'Retry-After' => '7',
        ])]);

        $response = $this->source()->fetch('madison420ivy');

        $this->assertSame(200, $response->status);
        $this->assertSame($this->upstreamFixture('onlyfans_profile'), $response->body);
        $this->assertSame(self::NOW_MS, $response->observedRevision, 'the API has no revision: fetch time orders writes');
        $this->assertSame(['content-type' => 'application/json', 'retry-after' => '7'], $response->headers);
        $this->assertGreaterThanOrEqual(0, $response->durationMs);
    }

    #[Test]
    public function the_real_payload_parses_into_a_profile(): void
    {
        Http::fake(['*' => Http::response($this->upstreamFixture('onlyfans_profile'))]);

        $data = ProfileResponseParser::default()->parse($this->source()->fetch('madison420ivy'), 'madison420ivy');

        $this->assertSame(121000, $data->likes);
        $this->assertSame(self::NOW_MS, $data->revision);
        $this->assertSame('Madison Ivy', $data->name);
    }

    #[Test]
    public function a_rejected_signature_is_reported_as_unauthorized(): void
    {
        // What the live API answers to an unsigned or badly signed request (evidence/live-fetch.md).
        Http::fake(['*' => Http::response('{"error":{"code":0,"message":"Something went wrong. [29141B1D]"}}', 400)]);

        $response = $this->source()->fetch('madison420ivy');

        $this->assertSame(401, $response->status, 'pause the account (stale rules or session), do not mark the profile failed');
    }

    #[Test]
    public function any_other_400_is_left_alone(): void
    {
        Http::fake(['*' => Http::response('{"error":{"code":101,"message":"Wrong request"}}', 400)]);

        $this->assertSame(400, $this->source()->fetch('madison420ivy')->status);
    }

    #[Test]
    public function an_oversized_body_is_not_read_past_the_cap(): void
    {
        Http::fake(['*' => Http::response(str_repeat('x', 3 * 1024 * 1024))]);

        $response = $this->source()->fetch('madison420ivy');

        $this->assertSame(ProfileResponseParser::MAX_BODY_BYTES + 1, strlen($response->body));
        $this->expectException(MalformedResponse::class);
        ProfileResponseParser::default()->parse($response, 'madison420ivy');
    }

    #[Test]
    public function transport_failures_are_thrown(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);

        $this->expectException(ConnectionException::class);
        $this->source()->fetch('madison420ivy');
    }
}
