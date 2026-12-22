# WP Checkpoint

Backup, migration and safe updates for WordPress. **Restores are always free, and every change can be undone.**

> 🚧 Early development — not ready for production use yet.

## What it does

- **Backup & migrate** complete sites of any size, in chunks that work on shared hosting.
- **Restore without limits** — no size caps, no paywall on restoring.
- **Open archive format** — standard zip/tar with a JSON manifest; you can restore by hand without the plugin.
- **Checkpoints before risky changes** — updates, search & replace and rollbacks can be undone.
- **Conflict troubleshooting** — find the plugin that breaks your site without affecting visitors.
- **Import from other backup plugins**, starting with `.wpress` archives.

## Documentation

Full documentation, including the open archive format specification, will be published on [wpcheckpoint.com](https://wpcheckpoint.com) before the first public release.

## Development

Requirements: PHP 7.4+, Composer 2, Node.js 20+, Docker. Clone into a folder named `wp-checkpoint` (wp-env mounts the plugin under that name):

```bash
git clone https://github.com/Belvast-Innovation/WP-Checkpoint.git wp-checkpoint
```

Then install the tooling and run the checks:

```bash
composer install          # PHPCS, PHPStan, PHPUnit (development only, nothing ships in the plugin)
npm install               # @wordpress/env
composer lint             # WordPress Coding Standards + PHP 7.4 compatibility
composer analyse          # PHPStan
composer test:unit        # pure PHP unit tests, no WordPress needed
```

The integration tests run inside a WordPress install managed by wp-env, so Docker must be running:

```bash
npx wp-env start          # first start downloads images; site at http://localhost:8888 (admin / password)
npm run test:integration  # runs the suite (bin/test-integration.sh) inside the tests container
npm run test:integration:multisite  # same suite with WordPress installed as a network
npm run check:plugin      # builds and checks the package (bin/build-dist.sh), then runs Plugin Check on it
npx wp-env stop
```

The integration scripts pass `WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress` into the tests container so the storage-protection test can make a real HTTP request against the tests web server; without it that one test is skipped.

A run starts only under the WordPress test library of the site's own WordPress version: `bin/wp-env-run.sh`, which the scripts go through, reads the version of the library wp-env holds, and `bin/test-integration.sh` says both versions and stops when they differ. `npx wp-env start --update` puts them in step again; it replaces the WordPress directories of both sites, the contents of their `wp-content` included, and keeps their databases. The sites do not update WordPress by themselves (`.wp-env.json`), so the version changes at that step only.

CI runs the suite on the newest WordPress and on the two branches before it, the older of them being the "Requires at least" of the plugin. Which versions those are is worked out when a job starts, from what api.wordpress.org says (`php bin/wp-versions.php list` prints them); `WP_ENV_CORE` set to the address `php bin/wp-versions.php env n-1` prints makes `npx wp-env start --update` install that version and its test library here.

The plugin's WP-CLI commands need WP-CLI 2.12 or newer and refuse to run under an older one. The tests that start WP-CLI run with the container's own `wp`, or with a pinned release: `sh bin/wp-cli-pinned.sh 2.12.0` on the host fetches it once into the test output directory, and `WPCHECKPOINT_TEST_WP_CLI=2.12.0` in the container command makes the run use it. One test runs a WP-CLI older than 2.12 to see the plugin's commands refuse: the container's own `wp` when it is that old (the PHP 7.4 image's 2.7.1), or the pinned one `WPCHECKPOINT_TEST_OLD_WP_CLI=2.7.1` names (fetched the same way); with neither, it is skipped.

`bin/full-run.sh` runs what a change is judged by here, one after another: the suite on a single site and on a multisite, then the tests that start WP-CLI under the pinned 2.12.0 and 3.0.1. Every step hands the tests the pinned 2.7.1 and fails if the test of the refusal is skipped; `--without-old-wp-cli` leaves that out, and the run's first line says so. Each run's files (its status, each step's output and junit results) are named after the commit checked out and the moment it started, so no run writes over another's; a working tree that is not that commit is run all the same, with `-dirty` in every name and said in capitals at the start and the end. A step that fails does not stop the others: the summary at the end says each step's result, and the script fails when any did.

Whatever starts it, `bin/test-integration.sh` puts the run's stamp (`<commit>-<YYYYMMDD>T<HHMMSS>Z`) in the name of every result file named by a relative path (`--log-junit junit.xml` writes `junit-<stamp>.xml`) and does not start when that name is there already; `bin/mutate.php` names its files the same way.

`npx wp-env run cli wp ...` runs WP-CLI against the development site, `npx wp-env destroy` throws the containers away. Continuous integration runs the same commands on PHP 7.4, 8.1, 8.3 and 8.4 (integration tests on 8.3).

See [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.

## Environment check

The Tools tab lists what the plugin found on the host: PHP version and extensions, the memory and time limits of both the admin page and the task runtime (measured through a loopback request to the plugin's own REST route), database version and size, free disk space, the storage directory and its protection, and whether the site can reach itself. A plain-text report with paths replaced by placeholders and credentials removed can be copied into a support request; it does not contain the site address.

## Storage location

Backups, temporary files and logs live in a directory the plugin creates on first use: next to the WordPress directory when that is outside the document root, otherwise `wp-content/wp-checkpoint-{random}/` with `index.php` and `.htaccess` deny rules (the admin page warns when the server ignores them and shows the matching nginx rule). Define `WPCHECKPOINT_STORAGE_DIR` in `wp-config.php` to use a directory of your own; the plugin only ever deletes the sub-directories and files it created there.

The directory is bound to the installation (a random ID in the options plus a hash of the WordPress directory), so a cloned site never writes into the original site's backups. Release-based deployments (Deployer, Capistrano, Trellis) change the WordPress directory on every release; the plugin then shows the previous directory, explains what it found and lets an administrator continue with it after confirming, optionally trusting the deployment root so later releases are taken over automatically.

## Security

Please report vulnerabilities privately — see [SECURITY.md](SECURITY.md).

## License

[GPL-2.0-or-later](LICENSE). WP Checkpoint is not affiliated with or endorsed by the WordPress Foundation or WordPress.org.
