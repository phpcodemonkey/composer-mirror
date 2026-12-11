# composer-mirror

A tiny [Composer](https://getcomposer.org/) plugin that injects a repository
mirror (typically a self-hosted Packagist proxy, such as the one built into
[Packeton](https://github.com/vtsykun/packeton)) into **every** project at
resolve time, driven by machine-level configuration, with **no per-project
`composer.json` changes**.

Install it once, globally, point it at your mirror, and every
`composer update` / `composer require` transparently resolves through the mirror
for the speed of a local cache. Because it only *prepends* a repository, your
`composer.lock` still records whatever `dist` URLs the mirror serves: a
passthrough mirror keeps upstream (e.g. GitHub) URLs, so committed locks stay
portable for teammates and CI who don't have the mirror.

## Why not `wikimedia/composer-merge-plugin`?

The merge plugin is excellent, but it reads `extra.merge-plugin.include` from
**each project's** `composer.json`, a committed, per-project footprint. This
plugin needs nothing in the project at all: configuration lives at the machine
level, so it works across every checkout you already have.

## Install

```bash
composer global require phpcodemonkey/composer-mirror
```

Composer will ask to trust the plugin (it runs code). Allow it:

```bash
composer global config allow-plugins.phpcodemonkey/composer-mirror true
```

## Configure

The mirror URL is resolved in priority order:

1. **Per-project override:** `extra.composer-mirror.url` in a project's `composer.json`
2. **Environment variable:** `COMPOSER_MIRROR_URL` (the zero-footprint path; set it in your shell profile)
3. **Global config:** `extra.composer-mirror.url` in `$COMPOSER_HOME/composer.json`

The simplest, truly global setup is the environment variable:

```bash
# ~/.zshrc or ~/.bashrc
export COMPOSER_MIRROR_URL="https://packages.example.ts.net/mirror/packagist"
```

Or machine-wide via global config:

```json
// $COMPOSER_HOME/composer.json
{
    "extra": {
        "composer-mirror": {
            "url": "https://packages.example.ts.net/mirror/packagist",
            "canonical": true
        }
    }
}
```

Credentials for a private mirror go in `auth.json` as usual, for example
`composer config --global --auth http-basic.packages.example.ts.net <user> <token>`.

### Options

| Key         | Env                        | Default | Meaning |
|-------------|----------------------------|---------|---------|
| `url`       | `COMPOSER_MIRROR_URL`      | (none)  | Composer repository URL to inject. If unset, the plugin is inert. |
| `canonical` | `COMPOSER_MIRROR_CANONICAL`| `true`  | `true`: mirror is preferred and shadows `packagist.org` for packages it serves (the cache benefit). `false`: mirror is merged alongside packagist. |
| `fallback`  | `COMPOSER_MIRROR_FALLBACK` | `false` | `true`: during a mirror outage, get packages from `packagist.org`. See [When the mirror is down](#when-the-mirror-is-down) first. |
| `disable`   | (none)                     | `false` | Per-project opt-out. Set in a project's `extra.composer-mirror` to skip injection there. |

## How it works

On plugin activation the plugin calls
`RepositoryManager::prependRepository()` with a `composer`-type repository
pointing at your mirror. Prepending gives it priority over the implicit
`packagist.org` repository. It only affects resolution (`update` / `require`);
`composer install` replays the lock and never consults it.

## When the mirror is down

Composer treats an unreachable repository as a fatal error, so by default a
mirror outage stops `composer update` and `composer require` in every project,
unless the metadata they need is already in Composer's cache.

Turn on `fallback` to carry on with `packagist.org` instead:

```bash
composer global config --json extra.composer-mirror.fallback true
```

During an outage you then see a warning, and packages come from `packagist.org`:

```
[composer-mirror] mirror unavailable, not using it for packages: ...
```

> **Leave this off if your mirror also hosts private packages.** During an outage
> their names would be looked up on `packagist.org`, where anyone could have
> registered them (dependency confusion).

What to expect with `fallback` on:

- **Only outages count:** a failed connection, a timeout, or an HTTP 408, 429 or
  5xx response. A wrong URL, wrong credentials or an untrusted certificate is
  still an error.
- **`composer audit` still fails**, because security data from the mirror cannot be
  checked. During `update` and `install`, Composer warns and continues by default;
  see its `policy.ignore-unreachable` setting.
- **Strict mode still fails**, as there is nothing to fall back to.
- **An unresponsive host is slow.** Composer tries several times before giving up,
  so a mirror that never answers adds around 40 seconds to each command that
  contacts it. A mirror that refuses the connection adds almost nothing.

## Strict mode (no packagist.org fallback)

By design this plugin is purely **additive**: it prepends the mirror but leaves
`packagist.org` enabled, so packages the mirror does not have can still be found.

It can also cover for a mirror outage, if you ask it to: see
[When the mirror is down](#when-the-mirror-is-down).

If you want to force *all* resolution through the mirror (no packagist fallback,
for supply-chain control or dependency-confusion hardening), that is a deliberate,
**per-project** decision. Disable packagist in that project's `composer.json`:

```json
{
    "repositories": {
        "packagist.org": false
    }
}
```

(See [Composer: disabling packagist.org](https://getcomposer.org/doc/05-repositories.md#disabling-packagistorg).)

The plugin intentionally does **not** do this for you. Composer only supports
disabling packagist at config-parse time (before plugins load) and offers no
clean plugin API to remove a repository; but more to the point, a global switch
that silently dropped packagist in every project would make any package missing
from the mirror unresolvable everywhere. Opt in where you mean it.

## TLS with a private-CA mirror (and Docker)

> **Publicly-trusted certificate? Skip this section.** If your mirror serves a
> certificate from a public CA (for example a Tailscale-issued Let's Encrypt
> certificate on a `*.ts.net` name), Composer already trusts it and none of the
> steps below are needed. They apply only when the mirror uses a private CA.

If your mirror is served behind a reverse proxy that terminates TLS with a
**private/internal CA** (for example a self-hosted [Caddy](https://caddyserver.com/),
which mints its own local authority), Composer must trust that CA or resolution
fails with `curl error 60 … unable to get local issuer certificate`.

Resist adding `config.cafile` to a project's `composer.json`: the path is
machine-specific (e.g. a Homebrew bundle on macOS), so it is committed pollution
that is wrong for teammates and invalid on Linux CI. Keep CA trust at the
**machine level**, matching this plugin's zero-per-project-footprint model:

- **On the host:** point PHP at a CA bundle that includes the proxy root via
  `openssl.cafile` in `php.ini`. Composer's `composer/ca-bundle` auto-detects it,
  so no `cafile` is needed in any `composer.json`.
- **In a container:** set the `SSL_CERT_FILE` environment variable to a mounted
  bundle that includes the proxy root. `ca-bundle` checks `SSL_CERT_FILE` *first*
  (before `openssl.cafile`), and OpenSSL honours it process-wide, so Composer and
  all PHP TLS trust the CA with no image rebuild and no `update-ca-certificates`.
  Keep it in a **gitignored** compose override so nothing host-specific is
  committed:

  ```yaml
  # docker-compose.override.yml (gitignored)
  services:
    php:
      environment:
        SSL_CERT_FILE: /path/to/bundle-including-proxy-root.pem
      volumes:
        - /path/to/bundle-dir:/path/to/bundle-dir:ro
  ```

The bundle must be a **combined** file (public roots **plus** the proxy root):
a single-cert file would drop the public roots and break TLS to
`github.com`/`packagist.org`. Use a `cafile`/`SSL_CERT_FILE` (a bundle file),
**not** `openssl.capath`, because OpenSSL's hashed-directory lookup can fail to match a
Caddy-style root by name.

Combined with the injection above, this is a fully transparent, zero-footprint
setup: the plugin adds the mirror **repository** and machine-level CA trust
handles the **TLS**, leaving nothing mirror- or host-specific in any tracked
file, on the host or in Docker.

## Safety

- **Point it only at a mirror/proxy, not a private-package host.** A packagist
  passthrough shadowing public names is safe; injecting a repository that hosts
  *private* packages globally risks dependency confusion (a private name
  shadowing a public one across unrelated projects).
- The plugin runs inert when no URL is configured, and per-project `disable`
  lets you exclude any project.

## Licence

MIT © Jeremy Coates
