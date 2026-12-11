<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror\Tests;

use Composer\Composer;
use Composer\Config;
use Composer\IO\NullIO;
use Composer\Package\RootPackageInterface;
use Composer\Repository\ComposerRepository;
use Composer\Repository\FilterRepository;
use Composer\Repository\RepositoryManager;
use Composer\Util\HttpDownloader;
use PhpCodeMonkey\ComposerMirror\MirrorRepository;
use PhpCodeMonkey\ComposerMirror\Plugin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
     * @return iterable<string, array{array<array-key, mixed>, bool, 2?: array<string, mixed>}>
     */
    public static function repositories(): iterable
    {
        $off = ['packagist.org' => false];
        $packagist = ['type' => 'composer', 'url' => 'https://repo.packagist.org'];

        yield 'default packagist' => [[], true];
        yield 'not asked for' => [[], false, []];
        yield 'turned off' => [[], false, ['fallback' => false]];
        yield 'packagist re-declared by URL' => [[$packagist], true];
        yield 'packagist disabled' => [$off, false];
        yield 'packagist disabled, private host kept' => [[$off, ['type' => 'composer', 'url' => 'https://packages.test']], false];
        yield 'packagist disabled, similarly named host' => [[$off, ['type' => 'composer', 'url' => 'https://notpackagist.org']], false];
        yield 'packagist disabled, similarly named path' => [[$off, ['type' => 'path', 'url' => '../packagist.org']], false];
    }

    /**
     * @param array<array-key, mixed> $repositories
     * @param array<string, mixed>    $settings
     */
    #[DataProvider('repositories')]
    public function testOutageFallbackIsOptInAndNeedsPackagist(
        array $repositories,
        bool $expectFallback,
        array $settings = ['fallback' => true],
    ): void {
        $config = new Config(false);
        $config->merge([
            'config' => ['home' => $this->home, 'cache-repo-dir' => '/dev/null'],
            'repositories' => $repositories,
        ]);

        $package = $this->createStub(RootPackageInterface::class);
        $package->method('getExtra')->willReturn(['composer-mirror' => ['url' => 'https://mirror.test'] + $settings]);

        $manager = new RepositoryManager(new NullIO(), $config, $this->createStub(HttpDownloader::class));
        $manager->setRepositoryClass('composer', ComposerRepository::class);

        $composer = $this->createStub(Composer::class);
        $composer->method('getConfig')->willReturn($config);
        $composer->method('getPackage')->willReturn($package);
        $composer->method('getRepositoryManager')->willReturn($manager);

        (new Plugin())->activate($composer, new NullIO());

        $added = $manager->getRepositories()[0];
        self::assertInstanceOf(FilterRepository::class, $added);
        self::assertSame(
            $expectFallback ? MirrorRepository::class : ComposerRepository::class,
            $added->getRepository()::class,
        );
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
