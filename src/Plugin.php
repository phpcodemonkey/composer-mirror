<?php

declare(strict_types=1);

namespace PhpCodeMonkey\ComposerMirror;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;
use Composer\Repository\ConfigurableRepositoryInterface;
use Composer\Repository\RepositoryInterface;

/**
 * Injects a Composer repository (typically a self-hosted Packagist mirror/proxy
 * such as Packeton) into every project at resolve time, driven by machine-level
 * configuration. Installed globally, a single setting routes all
 * `composer update` / `composer require` runs through the mirror with no
 * per-project composer.json changes.
 *
 * The configuration precedence lives in {@see Configuration}; this class only
 * gathers the raw inputs (env, global composer.json) and performs the Composer
 * wiring.
 */
final class Plugin implements PluginInterface
{
    private const EXTRA_KEY = 'composer-mirror';
    private const REPOSITORY_NAME = 'composer-mirror';

    public function activate(Composer $composer, IOInterface $io): void
    {
        $config = new Configuration(
            $this->localExtra($composer),
            $this->envString('COMPOSER_MIRROR_URL'),
            $this->envString('COMPOSER_MIRROR_CANONICAL'),
            $this->globalExtra($composer),
            $this->envString('COMPOSER_MIRROR_FALLBACK'),
        );

        if ($config->isDisabled()) {
            $io->debug('[composer-mirror] disabled for this project (extra.composer-mirror.disable)');

            return;
        }

        $url = $config->url();
        if ($url === null) {
            // Nothing configured anywhere, so stay entirely out of the way.
            return;
        }

        $manager = $composer->getRepositoryManager();

        if ($this->alreadyPresent($manager->getRepositories(), $url)) {
            $io->debug(sprintf('[composer-mirror] repository already declared, skipping: %s', $url));

            return;
        }

        $canonical = $config->canonical();

        // Even when asked for, falling back needs packagist.org to fall back to. Without
        // it, let Composer report an outage as the error it is.
        $type = 'composer';
        if ($config->fallback() && $this->hasPackagist($composer->getConfig()->getRepositories())) {
            $type = self::REPOSITORY_NAME;
            $manager->setRepositoryClass($type, MirrorRepository::class);
        }

        $repository = $manager->createRepository(
            $type,
            ['url' => $url, 'canonical' => $canonical],
            self::REPOSITORY_NAME,
        );
        $manager->prependRepository($repository);

        $io->write(
            sprintf(
                '<info>[composer-mirror]</info> routing through mirror: %s%s',
                $url,
                $canonical ? '' : ' (non-canonical)',
            ),
            true,
            IOInterface::VERBOSE,
        );
    }

    public function deactivate(Composer $composer, IOInterface $io): void {}

    public function uninstall(Composer $composer, IOInterface $io): void {}

    /**
     * @return array<string, mixed>
     */
    private function localExtra(Composer $composer): array
    {
        $extra = $composer->getPackage()->getExtra()[self::EXTRA_KEY] ?? [];

        return is_array($extra) ? $extra : [];
    }

    private function envString(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<int, RepositoryInterface> $repositories
     */
    private function alreadyPresent(array $repositories, string $url): bool
    {
        foreach ($repositories as $repository) {
            if (!$repository instanceof ConfigurableRepositoryInterface) {
                continue;
            }
            $config = $repository->getRepoConfig();
            if (isset($config['url']) && is_string($config['url']) && Configuration::normalise($config['url']) === $url) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether packagist.org is still enabled, either by default or re-declared by
     * URL (which makes Composer drop its default entry).
     *
     * @param array<array-key, mixed> $repositories
     */
    private function hasPackagist(array $repositories): bool
    {
        foreach ($repositories as $name => $repository) {
            if (!is_array($repository)) {
                continue;
            }
            if ($name === 'packagist.org') {
                return true;
            }
            $host = is_string($repository['url'] ?? null) ? parse_url($repository['url'], PHP_URL_HOST) : null;
            if (is_string($host) && preg_match('/(^|\.)packagist\.org$/i', $host) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read extra.composer-mirror from the global COMPOSER_HOME/composer.json.
     *
     * Resolves the home via Composer's own configuration rather than re-deriving
     * it from environment variables. Hand-rolling the lookup gets it subtly wrong
     * on Linux, where Composer defaults COMPOSER_HOME to ~/.config/composer (XDG)
     * rather than ~/.composer, so a global plugin running against a container's
     * mounted home would silently read the wrong path and stay inert.
     *
     * @return array<string, mixed>
     */
    private function globalExtra(Composer $composer): array
    {
        $home = $composer->getConfig()->get('home');
        if (!is_string($home) || $home === '') {
            return [];
        }

        $file = rtrim($home, '/') . '/composer.json';
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        /** @var mixed $data */
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return [];
        }

        $extra = $data['extra'][self::EXTRA_KEY] ?? [];

        return is_array($extra) ? $extra : [];
    }
}
