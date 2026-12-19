<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function upstreamFixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/upstream/{$name}.json"));
    }

    /**
     * Fakes the upstream profile endpoint for one username. Each item is a
     * fixture name (served with 200) or [status, body]. Any other request fails
     * the test.
     *
     * @param  list<string|array{int, string}>  $responses
     */
    protected function fakeUpstream(string $username, array $responses): ResponseSequence
    {
        $sequence = Http::sequence();

        foreach ($responses as $response) {
            [$status, $body] = is_string($response) ? [200, $this->upstreamFixture($response)] : $response;
            $sequence->push($body, $status, $body === '' ? [] : ['Content-Type' => 'application/json']);
        }

        Http::preventStrayRequests();
        Http::fake([rtrim((string) config('fake_upstream.base_url'), '/')."/fake-upstream/users/{$username}" => $sequence]);

        return $sequence;
    }
}
