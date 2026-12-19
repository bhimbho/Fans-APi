<?php

namespace Tests\Unit\OnlyFans;

use App\Sources\OnlyFans\SigningRules;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SigningRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'static_param' => 'abc',
            'format' => '11111:{}:{:x}:abcdef01',
            'checksum_indexes' => [0, 1, 39],
            'checksum_constant' => -100,
            'app_token' => 'token',
        ];
    }

    #[Test]
    public function it_reads_the_format_style_of_rules_file(): void
    {
        $rules = SigningRules::fromArray(self::valid());

        $this->assertSame('abc', $rules->staticParam);
        $this->assertSame('11111', $rules->prefix);
        $this->assertSame('abcdef01', $rules->suffix);
        $this->assertSame([0, 1, 39], $rules->checksumIndexes);
        $this->assertSame(-100, $rules->checksumConstant);
        $this->assertSame('token', $rules->appToken);
    }

    #[Test]
    public function it_reads_the_prefix_and_suffix_style_of_rules_file(): void
    {
        $rules = SigningRules::fromArray([
            'static_param' => 'abc',
            'prefix' => '22222',
            'suffix' => 'deadbeef',
            'checksum_indexes' => [5],
            'checksum_constant' => 728,
            'app-token' => 'token',
        ]);

        $this->assertSame('22222', $rules->prefix);
        $this->assertSame('deadbeef', $rules->suffix);
        $this->assertSame('token', $rules->appToken);
    }

    #[Test]
    public function it_reads_a_rules_json_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rules');
        file_put_contents($file, json_encode(self::valid()));

        try {
            $this->assertSame('abc', SigningRules::fromJsonFile($file)->staticParam);
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function a_missing_rules_file_is_reported_clearly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not found');

        SigningRules::fromJsonFile('/nonexistent/rules.json');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidRules(): array
    {
        $valid = self::valid();

        return [
            'missing static_param' => [array_diff_key($valid, ['static_param' => 1])],
            'empty static_param' => [['static_param' => ''] + $valid],
            'missing app token' => [array_diff_key($valid, ['app_token' => 1])],
            'no checksum indexes' => [['checksum_indexes' => []] + $valid],
            'index past the 40-character hash' => [['checksum_indexes' => [40]] + $valid],
            'negative index' => [['checksum_indexes' => [-1]] + $valid],
            'non-integer index' => [['checksum_indexes' => ['3']] + $valid],
            'non-integer constant' => [['checksum_constant' => '5'] + $valid],
            'format without both placeholders' => [['format' => '11111:{}:abcdef01'] + $valid],
            'neither format nor prefix and suffix' => [array_diff_key($valid, ['format' => 1])],
        ];
    }

    /** @param  array<string, mixed>  $rules */
    #[Test]
    #[DataProvider('invalidRules')]
    public function it_rejects_invalid_rules(array $rules): void
    {
        $this->expectException(InvalidArgumentException::class);

        SigningRules::fromArray($rules);
    }
}
