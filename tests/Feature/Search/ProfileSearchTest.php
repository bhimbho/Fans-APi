<?php

namespace Tests\Feature\Search;

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProfileSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Profile::factory()->lastValid()->create(['about' => 'Hello from Arizona']);
        Profile::factory()->create(['username' => 'someoneelse', 'name' => 'Someone Else', 'about' => 'nothing here']);
    }

    #[Test]
    public function scout_searches_username_name_and_about_case_insensitively(): void
    {
        $this->assertSame(['madison420ivy'], Profile::search('MADISON')->get()->pluck('username')->all());
        $this->assertSame(['madison420ivy'], Profile::search('ivy')->get()->pluck('username')->all());
        $this->assertSame(['madison420ivy'], Profile::search('arizona')->get()->pluck('username')->all());
        $this->assertSame([], Profile::search('nobody')->get()->all());
    }

    #[Test]
    public function search_is_synchronous_because_the_database_engine_has_no_index_to_update(): void
    {
        $this->assertFalse((bool) config('scout.queue'));
    }

    #[Test]
    public function the_api_searches_profiles(): void
    {
        $this->getJson('/api/profiles?q=madison')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.username', 'madison420ivy')
            ->assertJsonPath('data.0.likes', 120000)
            ->assertJsonPath('data.0.revision', 10);
    }

    #[Test]
    public function the_api_shows_one_profile_with_its_refresh_state(): void
    {
        Profile::query()->where('username', 'madison420ivy')->update([
            'last_failure_at' => now(), 'last_failure_reason' => 'rate limited', 'consecutive_failures' => 2,
        ]);

        $this->getJson('/api/profiles/madison420ivy')
            ->assertOk()
            ->assertJsonPath('data.username', 'madison420ivy')
            ->assertJsonPath('data.refresh.consecutive_failures', 2)
            ->assertJsonPath('data.refresh.last_failure_reason', 'rate limited')
            ->assertJsonStructure(['data' => ['refresh' => ['last_attempt_at', 'last_success_at', 'last_failure_at', 'next_refresh_at', 'pending_since']]]);

        $this->getJson('/api/profiles/MADISON420IVY')->assertOk();
        $this->getJson('/api/profiles/unknown-user')->assertNotFound();
    }
}
