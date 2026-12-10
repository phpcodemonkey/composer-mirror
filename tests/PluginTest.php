<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror\Tests;

use Composer\Composer;
use Composer\Config;
use PhpCodeMonkey\ComposerMirror\Plugin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Guards the global-config lookup, which must use the COMPOSER_HOME that
 * Composer itself resolved. Re-deriving it from environment variables gets it
 * wrong on Linux (Composer defaults to ~/.config/composer, not ~/.composer), so
 * a globally-installed plugin running against a container's mounted home would
 * silently read the wrong path and stay inert.
 */
#[CoversClass(Plugin::class)]
final class PluginTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/composer-mirror-test-' . uniqid('', true);
        mkdir($this->home);
    }

    protected function tearDown(): void
    {
        if (is_file($this->home . '/composer.json')) {
            unlink($this->home . '/composer.json');
        }
        if (is_dir($this->home)) {
            rmdir($this->home);
        }
    }

    public function testGlobalExtraIsReadFromComposerResolvedHome(): void
    {
        file_put_contents($this->home . '/composer.json', (string) json_encode([
            'extra' => [
                'composer-mirror' => [
                    'url' => 'https://mirror.test/mirror/packagist',
                    'canonical' => false,
                ],
            ],
        ]));

        $extra = $this->invokeGlobalExtra($this->home);

        self::assertSame(
            ['url' => 'https://mirror.test/mirror/packagist', 'canonical' => false],
            $extra,
        );
    }

    public function testGlobalExtraIsEmptyWhenHomeHasNoComposerJson(): void
    {
        self::assertSame([], $this->invokeGlobalExtra($this->home));
    }

    public function testGlobalExtraIsEmptyWhenHomeUnresolved(): void
    {
        self::assertSame([], $this->invokeGlobalExtra(''));
    }

    /**
     * @return array<string, mixed>
     */
    private function invokeGlobalExtra(string $home): array
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            static fn(string $key): mixed => $key === 'home' ? $home : null,
        );

        $composer = $this->createStub(Composer::class);
        $composer->method('getConfig')->willReturn($config);

        $method = new ReflectionMethod(Plugin::class, 'globalExtra');

        /** @var array<string, mixed> $result */
        $result = $method->invoke(new Plugin(), $composer);

        return $result;
    }
}
