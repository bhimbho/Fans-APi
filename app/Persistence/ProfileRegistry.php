<?php

namespace App\Persistence;

use App\Models\Account;
use App\Models\Profile;

/**
 * Starts tracking a username. Uses INSERT ... ON CONFLICT DO NOTHING on the
 * unique username index instead of read-then-insert, so concurrent callers
 * cannot create duplicates. An existing profile keeps its account.
 */
final class ProfileRegistry
{
    public function track(Account $account, string $username): Profile
    {
        $username = strtolower($username);
        $now = now();

        Profile::query()->insertOrIgnore([
            'account_id' => $account->getKey(),
            'username' => $username,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Profile::query()->where('username', $username)->sole();
    }
}
