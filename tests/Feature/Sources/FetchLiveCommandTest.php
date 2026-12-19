<?php

namespace Tests\Feature\Sources;

use App\Contracts\RequestSigner;
use App\Data\SignedHeaders;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FetchLiveCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(RequestSigner::class, new class implements RequestSigner
        {
            public function sign(string $path, string $userId = '0'): SignedHeaders
            {
                return new SignedHeaders('t', 's', '1', $userId);
            }
        });
    }

    #[Test]
    public function it_fetches_and_validates_one_profile_without_printing_its_values(): void
    {
        Http::fake(['*' => Http::response($this->upstreamFixture('onlyfans_profile'))]);

        $this->artisan('onlyfans:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('HTTP 200')
            ->expectsOutputToContain('valid profile')
            ->doesntExpectOutputToContain('121000')
            ->assertSuccessful();
    }

    #[Test]
    public function a_rejected_request_fails_with_the_reason(): void
    {
        Http::fake(['*' => Http::response('{"error":{"code":0,"message":"Something went wrong. [x]"}}', 400)]);

        $this->artisan('onlyfans:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('HTTP 401')
            ->expectsOutputToContain('unauthorized')
            ->assertFailed();
    }

    #[Test]
    public function a_malformed_profile_fails_with_the_parser_reason(): void
    {
        Http::fake(['*' => Http::response('{"username":"madison420ivy","name":"x"}')]);

        $this->artisan('onlyfans:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain('invalid profile (malformed): missing likes')
            ->assertFailed();
    }
}
