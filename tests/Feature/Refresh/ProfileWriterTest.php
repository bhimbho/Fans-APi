<?php

namespace Tests\Feature\Refresh;

use App\Data\ProfileData;
use App\Data\WriteResult;
use App\Models\Profile;
use App\Persistence\ProfileWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProfileWriterTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    private ProfileWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->profile = Profile::factory()->lastValid()->create();
        $this->writer = new ProfileWriter;
    }

    private function data(int $revision, int $likes, array $overrides = []): ProfileData
    {
        return new ProfileData(...['username' => 'madison420ivy', 'revision' => $revision, 'likes' => $likes] + $overrides);
    }

    #[Test]
    public function a_newer_revision_is_applied(): void
    {
        $result = $this->writer->apply($this->profile, $this->data(11, 121000));

        $this->assertSame(WriteResult::APPLIED, $result->outcome);
        $this->assertSame(11, $result->storedRevision);
        $this->profile->refresh();
        $this->assertSame(121000, $this->profile->likes);
        $this->assertSame(11, $this->profile->revision);
        $this->assertTrue($this->profile->last_success_at->isToday());
    }

    #[Test]
    public function the_same_revision_is_a_duplicate_and_changes_nothing(): void
    {
        $before = $this->profile->fresh()->toArray();

        $result = $this->writer->apply($this->profile, $this->data(10, 999));

        $this->assertSame(WriteResult::DUPLICATE, $result->outcome);
        $this->assertSame(10, $result->storedRevision);
        $after = $this->profile->fresh();
        $this->assertSame(120000, $after->likes);
        $this->assertEquals($before['last_success_at'], $after->toArray()['last_success_at']);
    }

    #[Test]
    public function an_older_revision_is_stale_and_changes_nothing(): void
    {
        $this->writer->apply($this->profile, $this->data(11, 121000));

        $result = $this->writer->apply($this->profile, $this->data(10, 120000));

        $this->assertSame(WriteResult::STALE_REVISION, $result->outcome);
        $this->assertSame(11, $result->storedRevision);
        $this->assertSame(121000, $this->profile->fresh()->likes);
    }

    #[Test]
    public function the_first_revision_for_a_profile_with_none_is_applied(): void
    {
        $fresh = Profile::factory()->create(['username' => 'newcomer']);

        $result = $this->writer->apply($fresh, new ProfileData(username: 'newcomer', revision: 1, likes: 0));

        $this->assertSame(WriteResult::APPLIED, $result->outcome);
        $this->assertSame(0, $fresh->fresh()->likes);
    }

    #[Test]
    public function fields_the_response_did_not_provide_keep_their_stored_values(): void
    {
        $this->writer->apply($this->profile, $this->data(11, 121000, ['name' => null, 'about' => null]));

        $this->profile->refresh();
        $this->assertSame('Madison Ivy', $this->profile->name);
        $this->assertSame('Fixture profile used by the fake upstream.', $this->profile->about);
    }

    #[Test]
    public function it_only_touches_its_own_profile(): void
    {
        $other = Profile::factory()->create(['likes' => 7, 'revision' => 3]);

        $this->writer->apply($this->profile, $this->data(11, 121000));

        $this->assertSame(7, $other->fresh()->likes);
        $this->assertSame(3, $other->fresh()->revision);
    }

    #[Test]
    public function a_successful_write_resets_the_failure_streak_but_keeps_the_failure_history(): void
    {
        $this->profile->update([
            'consecutive_failures' => 3,
            'last_failure_at' => now()->subHour(),
            'last_failure_reason' => 'server_error: HTTP 500',
        ]);

        $this->writer->apply($this->profile, $this->data(11, 121000));

        $this->profile->refresh();
        $this->assertSame(0, $this->profile->consecutive_failures);
        $this->assertNotNull($this->profile->last_failure_at);
        $this->assertSame('server_error: HTTP 500', $this->profile->last_failure_reason);
    }
}
