# Build and release

## Local build

Install dependencies and build the plugin archive:

```sh
composer install
composer build
```

The generated archive is `build/souhi-pm.phar`. Install it on every PocketMine backend and deploy the matching Souhi proxy build.

## Quality checks

```sh
composer csfixer-check
composer analyze
```

Use `composer csfixer` to apply the configured PHP CS Fixer rules before committing.

## Continuous integration

`.github/workflows/ci.yml` runs on pushes and pull requests targeting `main` or `dev`. It installs the PocketMine PHP runtime and Composer dependencies, checks formatting and PHPStan, then builds the PHAR.

## GitHub releases

Push a version tag matching `plugin.yml`, for example `v0.1.0`. The release workflow checks that the tag matches the plugin version, builds `souhi-pm.phar`, and attaches it to the GitHub release.
