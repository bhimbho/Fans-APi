<?php

namespace Tests\Feature\FakeUpstream;

use App\FakeUpstream\FakeUpstreamRoutes;
use App\FakeUpstream\ScenarioStore;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FakeUpstreamTest extends TestCase
{
    private ScenarioStore $scenarios;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests use their own Redis database so they never touch dev data.
        $this->assertSame('15', (string) config('database.redis.default.database'));
        Redis::connection()->flushdb();

        $this->scenarios = $this->app->make(ScenarioStore::class);
    }

    private function fixtureBody(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/upstream/{$name}.json"));
    }

    #[Test]
    public function it_serves_the_old_format_fixture_verbatim(): void
    {
        $this->scenarios->put('madison420ivy', ['steps' => [['fixture' => 'old_format']]]);

        $response = $this->get('/fake-upstream/users/madison420ivy');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('likes', 120000)
            ->assertJsonPath('revision', 10);
        $this->assertSame($this->fixtureBody('old_format'), $response->getContent());
    }

    #[Test]
    public function it_serves_the_new_nested_format(): void
    {
        $this->scenarios->put('madison420ivy', ['steps' => [['fixture' => 'new_format']]]);

        $this->get('/fake-upstream/users/madison420ivy')
            ->assertOk()
            ->assertJsonPath('profile.likes', 121000)
            ->assertJsonPath('revision', 11)
            ->assertJsonMissingPath('likes');
    }

    #[Test]
    public function an_unknown_username_gets_a_404(): void
    {
        $this->get('/fake-upstream/users/nobody')->assertNotFound();
    }

    #[Test]
    public function it_returns_429_without_retry_after_for_the_first_requests_then_recovers(): void
    {
        $this->scenarios->put('busy', ['steps' => [
            ['status' => 429, 'times' => 2],
            ['fixture' => 'new_format'],
        ]]);

        $first = $this->get('/fake-upstream/users/busy');
        $second = $this->get('/fake-upstream/users/busy');
        $third = $this->get('/fake-upstream/users/busy');

        $first->assertStatus(429)->assertHeaderMissing('Retry-After');
        $second->assertStatus(429)->assertHeaderMissing('Retry-After');
        $third->assertOk()->assertJsonPath('profile.likes', 121000);
    }

    #[Test]
    public function it_returns_429_for_a_time_window_then_recovers(): void
    {
        $this->scenarios->put('busy', ['steps' => [
            ['status' => 429, 'for_seconds' => 10],
            ['fixture' => 'new_format'],
        ]]);

        $this->get('/fake-upstream/users/busy')->assertStatus(429);

        $this->travel(11)->seconds();

        $this->get('/fake-upstream/users/busy')->assertOk();
    }

    #[Test]
    public function it_returns_500_with_an_empty_body(): void
    {
        $this->scenarios->put('broken', ['steps' => [['status' => 500, 'body' => '']]]);

        $response = $this->get('/fake-upstream/users/broken');

        $response->assertStatus(500);
        $this->assertSame('', $response->getContent());
    }

    #[Test]
    public function it_returns_401(): void
    {
        $this->scenarios->put('locked', ['steps' => [['status' => 401, 'body' => '']]]);

        $this->get('/fake-upstream/users/locked')->assertUnauthorized();
    }

    #[Test]
    public function a_slow_step_sleeps_before_responding(): void
    {
        Sleep::fake();
        $this->scenarios->put('slow', ['steps' => [['fixture' => 'new_format', 'delay_ms' => 6000]]]);

        $this->get('/fake-upstream/users/slow')->assertOk();

        Sleep::assertSequence([Sleep::for(6000)->milliseconds()]);
    }

    #[Test]
    public function it_serves_invalid_json_fixtures_without_trying_to_fix_them(): void
    {
        $this->scenarios->put('garbled', ['steps' => [['fixture' => 'invalid_json']]]);

        $response = $this->get('/fake-upstream/users/garbled');

        $response->assertOk();
        $this->assertSame($this->fixtureBody('invalid_json'), $response->getContent());
    }

    #[Test]
    public function a_step_can_serve_inline_json_for_workload_profiles(): void
    {
        $this->scenarios->put('workload-a-1', ['steps' => [
            ['json' => ['username' => 'workload-a-1', 'profile' => ['likes' => 5], 'revision' => 3]],
        ]]);

        $this->get('/fake-upstream/users/workload-a-1')
            ->assertOk()
            ->assertJsonPath('profile.likes', 5)
            ->assertJsonPath('revision', 3);
    }

    #[Test]
    public function setting_a_scenario_again_restarts_its_request_count(): void
    {
        $steps = ['steps' => [['status' => 429, 'times' => 1], ['fixture' => 'new_format']]];
        $this->scenarios->put('busy', $steps);
        $this->get('/fake-upstream/users/busy')->assertStatus(429);
        $this->get('/fake-upstream/users/busy')->assertOk();

        $this->scenarios->put('busy', $steps);

        $this->get('/fake-upstream/users/busy')->assertStatus(429);
    }

    #[Test]
    public function it_counts_requests_per_username(): void
    {
        $this->scenarios->put('a', ['steps' => [['fixture' => 'old_format']]]);
        $this->scenarios->put('b', ['steps' => [['fixture' => 'old_format']]]);

        $this->get('/fake-upstream/users/a');
        $this->get('/fake-upstream/users/a');
        $this->get('/fake-upstream/users/b');

        $this->assertSame(2, $this->scenarios->hits('a'));
        $this->assertSame(1, $this->scenarios->hits('b'));
    }

    #[Test]
    public function the_route_does_not_start_a_session(): void
    {
        $this->scenarios->put('madison420ivy', ['steps' => [['fixture' => 'old_format']]]);

        $this->get('/fake-upstream/users/madison420ivy')->assertCookieMissing(config('session.cookie'));
    }

    /** @return list<string> */
    private function registeredUris(): array
    {
        return array_map(fn ($route) => $route->uri(), Route::getRoutes()->getRoutes());
    }

    #[Test]
    public function the_route_is_registered_when_the_fake_upstream_is_enabled(): void
    {
        config(['fake_upstream.enabled' => true]);
        Route::setRoutes(new RouteCollection);

        FakeUpstreamRoutes::register();

        $this->assertContains('fake-upstream/users/{username}', $this->registeredUris());
    }

    #[Test]
    public function the_route_is_not_registered_when_the_fake_upstream_is_disabled(): void
    {
        config(['fake_upstream.enabled' => false]);
        Route::setRoutes(new RouteCollection);

        FakeUpstreamRoutes::register();

        $this->assertNotContains('fake-upstream/users/{username}', $this->registeredUris());
    }

    #[Test]
    public function the_fake_upstream_is_enabled_only_in_local_and_testing(): void
    {
        $this->assertTrue(FakeUpstreamRoutes::enabledFor('local'));
        $this->assertTrue(FakeUpstreamRoutes::enabledFor('testing'));
        $this->assertFalse(FakeUpstreamRoutes::enabledFor('production'));
        $this->assertFalse(FakeUpstreamRoutes::enabledFor('staging'));
    }
}
