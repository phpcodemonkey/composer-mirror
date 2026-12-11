<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror\Tests;

use Composer\Config;
use Composer\Downloader\MaxFileSizeExceededException;
use Composer\Downloader\TransportException;
use Composer\IO\BufferIO;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use PhpCodeMonkey\ComposerMirror\MirrorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use function React\Promise\reject;

#[CoversClass(MirrorRepository::class)]
final class MirrorRepositoryTest extends TestCase
{
    private const EMPTY_LOAD = ['namesFound' => [], 'packages' => []];

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function statuses(): iterable
    {
        yield 'connection failure' => [null, true];
        yield 'curl reports zero' => [0, true];
        yield 'request timeout' => [408, true];
        yield 'rate limited' => [429, true];
        yield 'server error' => [500, true];
        yield 'bad gateway' => [502, true];
        yield 'unavailable' => [503, true];
        yield 'unauthorised' => [401, false];
        yield 'forbidden' => [403, false];
        yield 'not found' => [404, false];
        yield 'network disabled by the user' => [499, false];
    }

    #[DataProvider('statuses')]
    public function testOnlyOutagesAreTreatedAsOutages(?int $status, bool $expected): void
    {
        self::assertSame($expected, MirrorRepository::isOutage(self::failure($status)));
    }

    public function testOversizedResponseIsNotAnOutage(): void
    {
        self::assertFalse(MirrorRepository::isOutage(new MaxFileSizeExceededException('too big')));
    }

    public function testUnreachableMirrorIsEmptyAndWarnsOnce(): void
    {
        $io = new BufferIO();
        $repository = $this->repository($io, $this->downloaderFailingWith(null));

        self::assertSame(self::EMPTY_LOAD, $repository->loadPackages(['psr/log' => null], ['stable' => 0], []));
        self::assertNull($repository->findPackage('psr/log', '*'));
        self::assertSame([], $repository->findPackages('psr/log'));
        self::assertSame([], $repository->getPackages());
        self::assertSame([], $repository->getPackageNames());
        self::assertSame([], $repository->search('log'));
        self::assertSame([], $repository->getProviders('psr/log-implementation'));
        self::assertFalse($repository->hasSecurityAdvisories());
        self::assertSame(['namesFound' => [], 'advisories' => []], $repository->getSecurityAdvisories([]));
        self::assertFalse($repository->hasFilter());
        self::assertSame(['filter' => []], $repository->getFilter([], []));
        self::assertSame([], $repository->getFilterLists());

        self::assertSame(1, substr_count($io->getOutput(), 'mirror unavailable, continuing without it'));
    }

    public function testMirrorIsNotContactedAgainAfterAnOutage(): void
    {
        $downloader = $this->createMock(HttpDownloader::class);
        $downloader->expects(self::once())->method('get')->willThrowException(self::failure(503));

        $repository = $this->repository(new BufferIO(), $downloader);
        $repository->loadPackages(['psr/log' => null], ['stable' => 0], []);
        $repository->loadPackages(['psr/container' => null], ['stable' => 0], []);
    }

    /**
     * The root file loads but the package metadata behind it does not.
     */
    public function testOutagePartWayThroughIsHandled(): void
    {
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willReturn(new Response(
            ['url' => 'https://mirror.test/packages.json'],
            200,
            [],
            '{"packages":[],"metadata-url":"/p2/%package%.json"}',
        ));
        $downloader->method('add')->willReturnCallback(static fn() => reject(self::failure(502)));

        $repository = $this->repository(new BufferIO(), $downloader);

        self::assertSame(self::EMPTY_LOAD, $repository->loadPackages(['psr/log' => null], ['stable' => 0], []));
    }

    public function testWrongCredentialsAreStillReported(): void
    {
        $repository = $this->repository(new BufferIO(), $this->downloaderFailingWith(401));

        $this->expectException(TransportException::class);
        $repository->loadPackages(['psr/log' => null], ['stable' => 0], []);
    }

    private function downloaderFailingWith(?int $status): HttpDownloader&Stub
    {
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willThrowException(self::failure($status));

        return $downloader;
    }

    private function repository(BufferIO $io, HttpDownloader $downloader): MirrorRepository
    {
        $config = new Config(false);
        $config->merge(['config' => ['cache-repo-dir' => '/dev/null']]);

        return new MirrorRepository(['url' => 'https://mirror.test'], $io, $config, $downloader);
    }

    private static function failure(?int $status): TransportException
    {
        $e = new TransportException('mirror failed');
        $e->setStatusCode($status);

        return $e;
    }
}
