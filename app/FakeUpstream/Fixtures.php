<?php

namespace App\FakeUpstream;

use RuntimeException;

/**
 * Reads response fixtures as raw strings. They are served byte for byte,
 * so broken fixtures (invalid JSON, wrong types) reach the client unchanged.
 */
final readonly class Fixtures
{
    public function __construct(private string $path) {}

    public function get(string $name): string
    {
        $file = "{$this->path}/{$name}.json";

        if (! is_file($file)) {
            throw new RuntimeException("Fake upstream fixture [{$name}] does not exist.");
        }

        return (string) file_get_contents($file);
    }
}
