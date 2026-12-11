<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror;

use Composer\Downloader\MaxFileSizeExceededException;
use Composer\Downloader\TransportException;
use Composer\IO\IOInterface;
use Composer\Repository\ComposerRepository;

/**
 * A Composer repository that steps aside when its server is unreachable.
 *
 * Composer treats an unreachable repository as fatal, so without this a mirror
 * outage would break resolution in every project. On the first sign of an
 * outage this warns once, then behaves as an empty repository for the rest of
 * the run, leaving the project's other repositories to resolve the packages.
 *
 * Only use it when there is something to fall back to: see {@see Plugin}. With
 * no other source, an empty answer would hide the real error, and would make
 * security checks look clean.
 *
 * Parameters are left untyped where Composer 2 releases differ, so the overrides
 * stay compatible with all of them.
 */
final class MirrorRepository extends ComposerRepository
{
    private bool $unavailable = false;

    /**
     * @param array<string, mixed> $repoConfig
     */
    public function __construct(array $repoConfig, private readonly IOInterface $mirrorIo, mixed ...$dependencies)
    {
        /** @psalm-suppress MixedArgument, InvalidArgument, TooFewArguments Passed through exactly as Composer supplied them. */
        parent::__construct($repoConfig, $mirrorIo, ...$dependencies);
    }

    public function findPackage($name, $constraint)
    {
        return $this->orWhenUnavailable(null, fn() => parent::findPackage($name, $constraint));
    }

    public function findPackages($name, $constraint = null)
    {
        return $this->orWhenUnavailable([], fn() => parent::findPackages($name, $constraint));
    }

    public function getPackages()
    {
        return $this->orWhenUnavailable([], fn() => parent::getPackages());
    }

    public function getPackageNames($packageFilter = null)
    {
        return $this->orWhenUnavailable([], fn() => parent::getPackageNames($packageFilter));
    }

    public function loadPackages(array $packageNameMap, array $acceptableStabilities, array $stabilityFlags, array $alreadyLoaded = [])
    {
        return $this->orWhenUnavailable(
            ['namesFound' => [], 'packages' => []],
            fn() => parent::loadPackages($packageNameMap, $acceptableStabilities, $stabilityFlags, $alreadyLoaded),
        );
    }

    public function search($query, $mode = 0, $type = null)
    {
        return $this->orWhenUnavailable([], fn() => parent::search($query, $mode, $type));
    }

    public function getProviders($packageName)
    {
        return $this->orWhenUnavailable([], fn() => parent::getProviders($packageName));
    }

    public function hasSecurityAdvisories(): bool
    {
        return $this->orWhenUnavailable(false, fn(): bool => parent::hasSecurityAdvisories());
    }

    public function getSecurityAdvisories(array $packageConstraintMap, bool $allowPartialAdvisories = false): array
    {
        return $this->orWhenUnavailable(
            ['namesFound' => [], 'advisories' => []],
            fn(): array => parent::getSecurityAdvisories($packageConstraintMap, $allowPartialAdvisories),
        );
    }

    public function hasFilter(): bool
    {
        return $this->orWhenUnavailable(false, fn(): bool => parent::hasFilter());
    }

    public function getFilter(array $packageConstraintMap, array $configuredLists): array
    {
        return $this->orWhenUnavailable(
            ['filter' => []],
            fn(): array => parent::getFilter($packageConstraintMap, $configuredLists),
        );
    }

    public function getFilterLists(): array
    {
        return $this->orWhenUnavailable([], fn(): array => parent::getFilterLists());
    }

    /**
     * Whether a failure means the server is unreachable or unwell. Anything else
     * (401, 403, 404, an invalid response) points to a wrong URL or credentials,
     * which should be reported rather than worked around.
     */
    public static function isOutage(TransportException $e): bool
    {
        if ($e instanceof MaxFileSizeExceededException) {
            return false;
        }

        // Connection, DNS and TLS failures never got as far as an HTTP status.
        $status = (int) $e->getStatusCode();

        return $status === 0 || $status === 408 || $status === 429 || $status >= 500;
    }

    /**
     * @template T
     *
     * @param T            $empty
     * @param callable(): T $operation
     *
     * @return T
     */
    private function orWhenUnavailable(mixed $empty, callable $operation): mixed
    {
        if ($this->unavailable) {
            return $empty;
        }

        try {
            return $operation();
        } catch (TransportException $e) {
            if (!self::isOutage($e)) {
                throw $e;
            }

            $this->unavailable = true;
            $this->mirrorIo->writeError(sprintf(
                '<warning>[composer-mirror] mirror unavailable, continuing without it: %s</warning>',
                $e->getMessage(),
            ));

            return $empty;
        }
    }
}
