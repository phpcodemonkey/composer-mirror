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

        $repository = $manager->createRepository(
            'composer',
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
