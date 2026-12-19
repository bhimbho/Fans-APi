<?php

namespace App\Console\Commands;

use App\Exceptions\Upstream\UpstreamException;
use App\Parsing\ProfileResponseParser;
use App\Sources\OnlyFans\OnlyFansSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

/**
 * One live request through the real adapter and parser, nothing stored.
 * Prints the outcome and which fields parsed, never the profile's values.
 */
#[Signature('onlyfans:fetch {username : the OnlyFans username to fetch}')]
#[Description('Fetch one profile from the real OnlyFans API and validate it (stores nothing)')]
class FetchLiveProfileCommand extends Command
{
    public function handle(OnlyFansSource $source, ProfileResponseParser $parser): int
    {
        $username = (string) $this->argument('username');

        try {
            $response = $source->fetch($username);
        } catch (ConnectionException $e) {
            $this->error('transport failure: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf('HTTP %d, %d bytes, %d ms', $response->status, strlen($response->body), $response->durationMs));

        $problem = match (true) {
            $response->status === 401, $response->status === 403 => 'unauthorized: the signing rules or session were rejected',
            $response->status === 429 => 'rate limited',
            $response->status >= 500 => 'upstream server error',
            $response->status < 200 || $response->status >= 300 => 'request rejected',
            default => null,
        };

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        try {
            $data = $parser->parse($response, $username);
        } catch (UpstreamException $e) {
            $this->error("invalid profile ({$e->kind()->value}): {$e->getMessage()}");

            return self::FAILURE;
        }

        $fields = array_keys(array_filter(get_object_vars($data), fn ($v) => $v !== null));
        $this->info('valid profile: likes and revision parsed');
        $this->line('fields present: '.implode(', ', $fields));

        return self::SUCCESS;
    }
}
