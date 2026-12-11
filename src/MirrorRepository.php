<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror;

use Composer\Downloader\TransportException;
use Composer\IO\IOInterface;
use Composer\Repository\ComposerRepository;

/**
 * A Composer repository that steps aside when its server is unreachable.
 *
 * Composer treats an unreachable repository as fatal, so without this a mirror
 * outage breaks resolution in every project. On the first sign of an outage this
 * warns once, then offers no packages for the rest of the run, leaving the
 * project's other repositories to provide them.
 *
 * Security data (advisories and filter lists) is different: an empty answer would
 * look like a clean bill of health, so those failures are always passed on, for
 * Composer to handle by its own policy for unreachable sources.
 *
 * Opt-in, and only used when there is something to fall back to: see {@see Plugin}.
 *
 * Parameters are left untyped where Composer 2 releases differ, so the overrides
 * stay compatible with all of them.
 */
final class MirrorRepository extends ComposerRepository
{
    /**
     * curl errors that mean the server could not be reached or went away. Anything
     * else, such as a certificate that fails verification, is reported as usual.
     */
    private const CONNECTION_ERRORS = [
        6,  // could not resolve host
        7,  // could not connect
        16, // HTTP/2 framing
        28, // timed out
        52, // empty reply
        55, // send failure
        56, // receive failure
        92, // HTTP/2 stream
    ];

    private ?TransportException $outage = null;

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
        return $this->orFail(fn(): bool => parent::hasSecurityAdvisories());
    }

    public function getSecurityAdvisories(array $packageConstraintMap, bool $allowPartialAdvisories = false): array
    {
        return $this->orFail(
            fn(): array => parent::getSecurityAdvisories($packageConstraintMap, $allowPartialAdvisories),
        );
    }

    public function hasFilter(): bool
    {
        return $this->orFail(fn(): bool => parent::hasFilter());
    }

    public function getFilter(array $packageConstraintMap, array $configuredLists): array
    {
        return $this->orFail(fn(): array => parent::getFilter($packageConstraintMap, $configuredLists));
    }

    public function getFilterLists(): array
    {
        return $this->orFail(fn(): array => parent::getFilterLists());
    }

    /**
     * Whether a failure is positively identified as an outage: the connection
     * failed, or the server answered that it is unwell or overloaded. Everything
     * else (401, 403, 404, a bad certificate, a malformed response) is reported.
     */
    public static function isOutage(TransportException $e): bool
    {
        if (preg_match('/^curl error (\d+) while downloading \S+(.*)$/s', $e->getMessage(), $match) === 1) {
            // Some curl builds report a certificate failure as "could not connect".
            return in_array((int) $match[1], self::CONNECTION_ERRORS, true)
                && stripos($match[2], 'certificate') === false;
        }

        $status = (int) $e->getStatusCode();

        return $status === 408 || $status === 429 || $status >= 500;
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
        if ($this->outage !== null) {
            return $empty;
        }

        try {
            return $operation();
        } catch (TransportException $e) {
            if (!self::isOutage($e)) {
                throw $e;
            }

            $this->recordOutage($e);

            return $empty;
        }
    }

    /**
     * Pass failures on, without making the user wait for a dead server again.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function orFail(callable $operation): mixed
    {
        if ($this->outage !== null) {
            throw $this->outage;
        }

        try {
            return $operation();
        } catch (TransportException $e) {
            if (self::isOutage($e)) {
                $this->recordOutage($e);
            }

            throw $e;
        }
    }

    private function recordOutage(TransportException $e): void
    {
        $this->outage = $e;
        $this->mirrorIo->writeError(sprintf(
            '<warning>[composer-mirror] mirror unavailable, not using it for packages: %s</warning>',
            $e->getMessage(),
        ));
    }
}
