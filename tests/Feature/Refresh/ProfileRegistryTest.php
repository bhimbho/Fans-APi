<?php

namespace Tests\Feature\Refresh;

use App\Models\Account;
use App\Models\Profile;
use App\Persistence\ProfileRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Duplicate or concurrent jobs must not create duplicate profiles. A single
 * PHP process cannot truly run two inserts at once, so these tests check the
 * two things that make it safe: the unique index, and an insert that does
 * nothing on conflict instead of read-then-insert.
 */
class ProfileRegistryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function tracking_the_same_username_twice_gives_one_profile(): void
    {
        $account = Account::factory()->create();
        $registry = new ProfileRegistry;

        $first = $registry->track($account, 'madison420ivy');
        $second = $registry->track($account, 'madison420ivy');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::query()->where('username', 'madison420ivy')->count());
    }

    #[Test]
    public function usernames_are_normalised_to_lower_case(): void
    {
        $account = Account::factory()->create();
        $registry = new ProfileRegistry;

        $registry->track($account, 'Madison420Ivy');
        $registry->track($account, 'madison420ivy');

        $this->assertSame(1, Profile::query()->count());
        $this->assertSame('madison420ivy', Profile::query()->sole()->username);
    }

    #[Test]
    public function an_existing_profile_keeps_its_account(): void
    {
        $owner = Account::factory()->create();
        $other = Account::factory()->create();
        $registry = new ProfileRegistry;

        $registry->track($owner, 'madison420ivy');
        $tracked = $registry->track($other, 'madison420ivy');

        $this->assertSame($owner->id, $tracked->account_id);
    }

    #[Test]
    public function the_database_refuses_a_duplicate_username_even_if_code_tries(): void
    {
        $profile = Profile::factory()->create(['username' => 'madison420ivy']);

        $this->expectException(UniqueConstraintViolationException::class);

        Profile::query()->insert(['account_id' => $profile->account_id, 'username' => 'madison420ivy']);
    }
}
