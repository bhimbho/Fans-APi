<?php

namespace App\Http\Controllers;

use App\FakeUpstream\Fixtures;
use App\FakeUpstream\ScenarioStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Sleep;

/**
 * Stands in for the upstream profile endpoint. It answers each request with
 * the next step of the username's scenario. Local and testing only.
 */
final class FakeUpstreamController
{
    public function __invoke(string $username, ScenarioStore $scenarios, Fixtures $fixtures): Response|JsonResponse
    {
        $scenario = $scenarios->get($username);

        if ($scenario === null) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        $step = $scenario->select($scenarios->hit($username), CarbonImmutable::now());

        if ($step->delayMs > 0) {
            Sleep::for($step->delayMs)->milliseconds();
        }

        $body = match (true) {
            $step->fixture !== null => $fixtures->get($step->fixture),
            $step->json !== null => json_encode($step->json, JSON_THROW_ON_ERROR),
            default => $step->body ?? '',
        };

        $headers = $step->headers;
        if ($body !== '') {
            $headers += ['Content-Type' => 'application/json'];
        }

        return new Response($body, $step->status, $headers);
    }
}
