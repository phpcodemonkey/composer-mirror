<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror;

/**
 * Resolves the plugin's effective configuration from three layers, in priority
 * order:
 *
 *   1. Local project    extra.composer-mirror   (per-project override)
 *   2. Environment       COMPOSER_MIRROR_URL / COMPOSER_MIRROR_CANONICAL
 *   3. Global composer   extra.composer-mirror   (COMPOSER_HOME/composer.json)
 *
 * Pure and side-effect free: every input is passed in, so the whole resolution
 * matrix is unit-testable without touching the environment, the filesystem, or
 * Composer internals. The {@see Plugin} gathers the raw inputs and constructs it.
 */
final class Configuration
{
    /**
     * @param array<string, mixed> $localExtra  Project's extra.composer-mirror (or [])
     * @param array<string, mixed> $globalExtra Global extra.composer-mirror (or [])
     */
    public function __construct(
        private readonly array $localExtra,
        private readonly ?string $envUrl,
        private readonly ?string $envCanonical,
        private readonly array $globalExtra,
    ) {}

    /**
     * A project opts out with extra.composer-mirror.disable = true. Only a
     * strict boolean true disables. Truthy-ish values (1, "yes") do not, to
     * avoid surprising opt-outs from loose config.
     */
    public function isDisabled(): bool
    {
        return ($this->localExtra['disable'] ?? null) === true;
    }

    /**
     * The mirror URL, or null when nothing is configured (the plugin then stays
     * inert). Whitespace-only values are ignored and the trailing slash trimmed.
     */
    public function url(): ?string
    {
        $candidates = [
            $this->localExtra['url'] ?? null,
            $this->envUrl,
            $this->globalExtra['url'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return self::normalise($candidate);
            }
        }

        return null;
    }

    /**
     * Whether the injected repository is canonical (preferred over packagist.org
     * for packages it serves, which is the point of a cache). Defaults to true.
     */
    public function canonical(): bool
    {
        if (array_key_exists('canonical', $this->localExtra)) {
            return (bool) $this->localExtra['canonical'];
        }

        if (is_string($this->envCanonical) && $this->envCanonical !== '') {
            return filter_var($this->envCanonical, FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('canonical', $this->globalExtra)) {
            return (bool) $this->globalExtra['canonical'];
        }

        return true;
    }

    public static function normalise(string $url): string
    {
        return rtrim(trim($url), '/');
    }
}
