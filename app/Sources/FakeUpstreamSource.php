<?php

namespace App\Sources;

use App\Contracts\ProfileSource;
use App\Data\FetchResponse;
use Illuminate\Http\Client\Factory as HttpFactory;

/** Fetches profiles from the local fake upstream (the `upstream` container). */
final readonly class FakeUpstreamSource implements ProfileSource
{
    /**
     * @param  float|null  $timeout  Seconds; null keeps Laravel's default (30s), as the legacy setup did.
     * @param  float|null  $connectTimeout  Seconds; null keeps Laravel's default (10s).
     */
    public function __construct(
        private HttpFactory $http,
        private string $baseUrl,
        private ?float $timeout = null,
        private ?float $connectTimeout = null,
    ) {}

    public function fetch(string $username): FetchResponse
    {
        $request = $this->http->baseUrl($this->baseUrl)->acceptJson();

        if ($this->timeout !== null) {
            $request->timeout($this->timeout);
        }
        if ($this->connectTimeout !== null) {
            $request->connectTimeout($this->connectTimeout);
        }

        $started = hrtime(true);
        $response = $request->get('/fake-upstream/users/'.rawurlencode($username));
        $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);

        $headers = [];
        foreach (FetchResponse::KEPT_HEADERS as $name) {
            $value = $response->header($name);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        return new FetchResponse($response->status(), $response->body(), $durationMs, $headers);
    }
}
