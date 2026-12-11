<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror\Tests;

use PhpCodeMonkey\ComposerMirror\Configuration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Configuration::class)]
final class ConfigurationTest extends TestCase
{
    public function testInertWhenNothingConfigured(): void
    {
        $config = new Configuration([], null, null, []);

        self::assertNull($config->url());
        self::assertFalse($config->isDisabled());
        self::assertTrue($config->canonical());
    }

    public function testUrlFromEnvironment(): void
    {
        $config = new Configuration([], 'https://mirror.test/mirror/packagist', null, []);

        self::assertSame('https://mirror.test/mirror/packagist', $config->url());
    }

    public function testLocalExtraUrlWinsOverEnvAndGlobal(): void
    {
        $config = new Configuration(
            ['url' => 'https://local.test'],
            'https://env.test',
            null,
            ['url' => 'https://global.test'],
        );

        self::assertSame('https://local.test', $config->url());
    }

    public function testEnvUrlWinsOverGlobal(): void
    {
        $config = new Configuration([], 'https://env.test', null, ['url' => 'https://global.test']);

        self::assertSame('https://env.test', $config->url());
    }

    public function testGlobalExtraUrlUsedAsLastResort(): void
    {
        $config = new Configuration([], null, null, ['url' => 'https://global.test']);

        self::assertSame('https://global.test', $config->url());
    }

    public function testUrlIsTrimmedAndTrailingSlashStripped(): void
    {
        $config = new Configuration([], '  https://mirror.test/mirror/packagist/  ', null, []);

        self::assertSame('https://mirror.test/mirror/packagist', $config->url());
    }

    public function testEmptyOrWhitespaceUrlCandidatesAreSkipped(): void
    {
        $config = new Configuration(['url' => '   '], '', null, ['url' => 'https://global.test']);

        self::assertSame('https://global.test', $config->url());
    }

    public function testCanonicalDefaultsToTrue(): void
    {
        self::assertTrue((new Configuration([], 'https://m.test', null, []))->canonical());
    }

    public function testLocalCanonicalFalseIsRespected(): void
    {
        self::assertFalse((new Configuration(['canonical' => false], 'https://m.test', null, []))->canonical());
    }

    #[DataProvider('canonicalEnvProvider')]
    public function testCanonicalFromEnvironment(string $value, bool $expected): void
    {
        self::assertSame($expected, (new Configuration([], 'https://m.test', $value, []))->canonical());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function canonicalEnvProvider(): array
    {
        return [
            'false string' => ['false', false],
            'zero'         => ['0', false],
            'true string'  => ['true', true],
            'one'          => ['1', true],
        ];
    }

    public function testLocalCanonicalWinsOverEnv(): void
    {
        self::assertTrue((new Configuration(['canonical' => true], 'https://m.test', 'false', []))->canonical());
    }

    public function testDisabledWhenLocalExtraDisableIsStrictlyTrue(): void
    {
        $config = new Configuration(['disable' => true, 'url' => 'https://m.test'], null, null, []);

        self::assertTrue($config->isDisabled());
    }

    public function testOnlyStrictTrueDisables(): void
    {
        self::assertFalse((new Configuration(['disable' => 1], null, null, []))->isDisabled());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, array<string, mixed>, bool}>
     */
    public static function fallbacks(): iterable
    {
        yield 'off by default' => [[], null, [], false];
        yield 'on globally' => [[], null, ['fallback' => true], true];
        yield 'on by environment' => [[], 'true', [], true];
        yield 'environment beats global' => [[], '0', ['fallback' => true], false];
        yield 'empty environment is ignored' => [[], '', ['fallback' => true], true];
        yield 'project beats the rest' => [['fallback' => false], '1', ['fallback' => true], false];
        yield 'on for a project' => [['fallback' => true], null, [], true];
        yield 'only strict true counts, globally' => [[], null, ['fallback' => 'yes'], false];
        yield 'only strict true counts, per project' => [['fallback' => 1], null, [], false];
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $global
     */
    #[DataProvider('fallbacks')]
    public function testFallback(array $local, ?string $env, array $global, bool $expected): void
    {
        self::assertSame($expected, (new Configuration($local, null, null, $global, $env))->fallback());
    }

    public function testNormaliseIsConsistent(): void
    {
        self::assertSame('https://x.test/path', Configuration::normalise('https://x.test/path/'));
        self::assertSame('https://x.test', Configuration::normalise('  https://x.test  '));
    }
}
