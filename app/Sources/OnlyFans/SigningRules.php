<?php

namespace App\Sources\OnlyFans;

use InvalidArgumentException;

/**
 * OnlyFans request-signing rules. They rotate, so they are loaded from a
 * JSON file instead of being hard-coded. Both published file layouts are
 * accepted: "format" ("PREFIX:{}:{:x}:SUFFIX") or separate prefix/suffix.
 */
final readonly class SigningRules
{
    /** Length of a SHA-1 hex digest; checksum indexes point into it. */
    private const int HASH_LENGTH = 40;

    /** @param  list<int>  $checksumIndexes */
    public function __construct(
        public string $staticParam,
        public string $prefix,
        public string $suffix,
        public array $checksumIndexes,
        public int $checksumConstant,
        public string $appToken,
    ) {
        if ($staticParam === '' || $appToken === '') {
            throw new InvalidArgumentException('Signing rules need a static_param and an app token.');
        }

        if ($checksumIndexes === []) {
            throw new InvalidArgumentException('Signing rules need at least one checksum index.');
        }

        foreach ($checksumIndexes as $index) {
            if (! is_int($index) || $index < 0 || $index >= self::HASH_LENGTH) {
                throw new InvalidArgumentException('Checksum indexes must be integers from 0 to 39.');
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        [$prefix, $suffix] = self::prefixAndSuffix($data);

        $constant = $data['checksum_constant'] ?? null;
        if (! is_int($constant)) {
            throw new InvalidArgumentException('checksum_constant must be an integer.');
        }

        $indexes = $data['checksum_indexes'] ?? null;
        if (! is_array($indexes) || ! array_is_list($indexes)) {
            throw new InvalidArgumentException('checksum_indexes must be a list.');
        }

        return new self(
            staticParam: (string) ($data['static_param'] ?? ''),
            prefix: $prefix,
            suffix: $suffix,
            checksumIndexes: $indexes,
            checksumConstant: $constant,
            appToken: (string) ($data['app_token'] ?? $data['app-token'] ?? ''),
        );
    }

    public static function fromJsonFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Signing rules file not found: {$path}");
        }

        return self::fromArray(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string}
     */
    private static function prefixAndSuffix(array $data): array
    {
        if (isset($data['format'])) {
            if (preg_match('/^([^:]*):\{\}:\{:x\}:([^:]*)$/', (string) $data['format'], $matches) !== 1) {
                throw new InvalidArgumentException('format must look like "PREFIX:{}:{:x}:SUFFIX".');
            }

            return [$matches[1], $matches[2]];
        }

        if (isset($data['prefix'], $data['suffix'])) {
            return [(string) $data['prefix'], (string) $data['suffix']];
        }

        throw new InvalidArgumentException('Signing rules need either format or prefix and suffix.');
    }
}
