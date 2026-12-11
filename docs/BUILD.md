# Build and release

## Local build

Use the Axolotl-PM PHP 8.4 runtime to install the locked dependencies and build the plugin archive:

```sh
composer install
composer build
```

The generated archive is `build/souhi-pm.phar`. Install it on every PocketMine backend and deploy the matching Souhi proxy build.

## Quality checks

```sh
composer csfixer-check
composer analyze
php tests/packet-pool.php
php tests/backend-actions.php
php tests/player-resync-codec.php
```

Use `composer csfixer` to apply the configured PHP CS Fixer rules before committing.
Composer scripts call PHP CS Fixer, PHPStan and the PHAR compiler directly.

## Continuous integration

`.github/workflows/ci.yml` runs on pushes and pull requests targeting `main` or `dev`. It checks the PHP 8.4 runtime against `composer.lock`, installs the locked dependencies, runs the quality checks above and builds the PHAR.

## GitHub releases

Push a version tag matching `plugin.yml`, for example `v0.1.0`. The release workflow invokes the same CI checks, verifies the tag against the plugin version and attaches the PHAR produced by that CI run.
