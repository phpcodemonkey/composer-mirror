<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror\Tests;

use Composer\Config;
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
     * @return iterable<string, array{TransportException, bool}>
     */
    public static function failures(): iterable
    {
        foreach ([6, 7, 16, 28, 52, 55, 56, 92] as $errno) {
            yield "curl $errno, connection" => [self::curlFailure($errno), true];
        }
        // Handshake, certificate and configuration problems.
        foreach ([1, 3, 35, 51, 58, 60, 77] as $errno) {
            yield "curl $errno, not an outage" => [self::curlFailure($errno), false];
        }
        foreach ([408, 429, 500, 502, 503] as $status) {
            yield "HTTP $status" => [self::httpFailure($status), true];
        }
        // 499 is Composer's own code for "network disabled by the user".
        foreach ([401, 403, 404, 499] as $status) {
            yield "HTTP $status" => [self::httpFailure($status), false];
        }
        yield 'certificate failure reported as curl 7' => [
            self::curlFailure(7, 'SSL certificate OpenSSL verify result: self-signed certificate (18)'),
            false,
        ];
        yield 'only the error is searched, not the URL' => [
            self::curlFailure(7, 'Could not connect to server', 'https://certificate.test/packages.json'),
            true,
        ];
        yield 'no status and not a curl error' => [new TransportException('unexpected response', 0), false];
    }

    #[DataProvider('failures')]
    public function testOnlyOutagesAreTreatedAsOutages(TransportException $e, bool $expected): void
    {
        self::assertSame($expected, MirrorRepository::isOutage($e));
    }

    public function testUnreachableMirrorIsEmptyAndWarnsOnce(): void
    {
        $io = new BufferIO();
        $repository = $this->repository($io, $this->downloaderFailingWith(self::curlFailure(7)));

        self::assertSame(self::EMPTY_LOAD, $repository->loadPackages(['psr/log' => null], ['stable' => 0], []));
        self::assertNull($repository->findPackage('psr/log', '*'));
        self::assertSame([], $repository->findPackages('psr/log'));
        self::assertSame([], $repository->getPackages());
        self::assertSame([], $repository->getPackageNames());
        self::assertSame([], $repository->search('log'));
        self::assertSame([], $repository->getProviders('psr/log-implementation'));

        self::assertSame(1, substr_count($io->getOutput(), 'mirror unavailable, not using it for packages'));
    }

    public function testMirrorIsNotContactedAgainAfterAnOutage(): void
    {
        $downloader = $this->createMock(HttpDownloader::class);
        $downloader->expects(self::once())->method('get')->willThrowException(self::httpFailure(503));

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
        $downloader->method('add')->willReturnCallback(static fn() => reject(self::httpFailure(502)));

        $repository = $this->repository(new BufferIO(), $downloader);

        self::assertSame(self::EMPTY_LOAD, $repository->loadPackages(['psr/log' => null], ['stable' => 0], []));
    }

    public function testWrongCredentialsAreStillReported(): void
    {
        $repository = $this->repository(new BufferIO(), $this->downloaderFailingWith(self::httpFailure(401)));

        $this->expectException(TransportException::class);
        $repository->loadPackages(['psr/log' => null], ['stable' => 0], []);
    }

    /**
     * @return iterable<string, array{callable(MirrorRepository): mixed}>
     */
    public static function securityChecks(): iterable
    {
        yield 'hasSecurityAdvisories' => [static fn(MirrorRepository $r): bool => $r->hasSecurityAdvisories()];
        yield 'getSecurityAdvisories' => [static fn(MirrorRepository $r): array => $r->getSecurityAdvisories([])];
        yield 'hasFilter' => [static fn(MirrorRepository $r): bool => $r->hasFilter()];
        yield 'getFilter' => [static fn(MirrorRepository $r): array => $r->getFilter([], [])];
        yield 'getFilterLists' => [static fn(MirrorRepository $r): array => $r->getFilterLists()];
    }

    /**
     * @param callable(MirrorRepository): mixed $check
     */
    #[DataProvider('securityChecks')]
    public function testSecurityChecksNeverLookClean(callable $check): void
    {
        $repository = $this->repository(new BufferIO(), $this->downloaderFailingWith(self::curlFailure(7)));

        $this->expectException(TransportException::class);
        $check($repository);
    }

    /**
     * @param callable(MirrorRepository): mixed $check
     */
    #[DataProvider('securityChecks')]
    public function testSecurityChecksFailAfterPackagesFellBack(callable $check): void
    {
        $downloader = $this->createMock(HttpDownloader::class);
        $downloader->expects(self::once())->method('get')->willThrowException(self::curlFailure(7));
        $repository = $this->repository(new BufferIO(), $downloader);

        self::assertSame(self::EMPTY_LOAD, $repository->loadPackages(['psr/log' => null], ['stable' => 0], []));

        $this->expectException(TransportException::class);
        $check($repository);
    }

    private function downloaderFailingWith(TransportException $e): HttpDownloader&Stub
    {
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willThrowException($e);

        return $downloader;
    }

    private function repository(BufferIO $io, HttpDownloader $downloader): MirrorRepository
    {
        $config = new Config(false);
        $config->merge(['config' => ['cache-repo-dir' => '/dev/null']]);

        return new MirrorRepository(['url' => 'https://mirror.test'], $io, $config, $downloader);
    }

    private static function httpFailure(int $status): TransportException
    {
        $e = new TransportException('The "https://mirror.test" file could not be downloaded', $status);
        $e->setStatusCode($status);

        return $e;
    }

    private static function curlFailure(
        int $errno,
        string $error = 'failed',
        string $url = 'https://mirror.test/packages.json',
    ): TransportException {
        return new TransportException("curl error $errno while downloading $url: $error");
    }
}
