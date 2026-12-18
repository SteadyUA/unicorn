# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Versions correspond to git tags (`vX.Y.Z`).

## [2.4.1] - 2026-12-18

### Fixed
- `uni:doctor` rejected a path repository whose directory name contains `-` or `.` (e.g. `./worker-media`) as invalid and stopped without checking anything else. Any directory inside the monorepo root is accepted now; a repository pointing outside of it (`../…`) or at a missing directory is reported.
- `uni:doctor` did not check the package of a path repository that names a single directory (e.g. `./site`) and reported 0 packages for it.
- `uni:doctor` stripped every leading `.` and `/` from a path repository url, so `./.tools/*` was checked as `./tools/*`.

## [2.4.0] - 2026-12-18

### Added
- `post-uni-install` script of a local package: runs in the package after `uni:install`, `uni:update` or `uni:version` has successfully reinstalled it, e.g. to restart a long-running process. It does not run after a rollback.
- `uni:doctor` reports backups left by an interrupted `uni:install`, `uni:update` or `uni:version`.

### Changed
- `uni:install` rolls back all packages if one of them fails, like `uni:update` and `uni:version`. It used to keep the packages that were installed successfully and restore only the failed one.
- `uni:install` keeps its backup with the `.bak` suffix. A `.install.bak` left by an interrupted run of an older version is no longer recovered automatically: rename it to `.bak` or remove it.
- `uni:update` of a local package installs it together with its dependents, so `post-update-scripts` now run for the updated package too. It used to be installed by a separate `composer uni:install` before them.

### Fixed
- `uni:install`, `uni:update` and `uni:version` could not undo their changes if another of them ran at the same time, or was called by a script of the running one: the second command deleted the backup of the first. Now only one of them runs at a time in a monorepo, a second one fails right away.
- PHP 8.4+ deprecation notices about implicitly nullable parameters, which made composer commands fail when deprecations are converted to errors.

## [2.3.1] - 2026-12-17

### Fixed
- `uni:install`, `uni:build` and `composer install` in a local package failed when a security advisory affected a version already present in the monorepo `composer.lock`. Such versions are now installed, like with a regular `composer install` from a lock file. New and updated dependencies are still checked when the monorepo lock is resolved. If CI relied on these commands to detect vulnerable versions, add a `composer audit` step.

## [2.3.0] - 2026-12-17

### Added
- The dependency policy (`config.policy`, or `config.audit` for older Composer versions) of the root `composer.json` applies to the whole monorepo: to the monorepo lock, to `uni:install` and other installs in local packages, and to `uni:build`. Exceptions for security advisories can now be kept in one place.

### Changed
- `config.policy` of the root `composer.json`, if present, replaces the one of a local package.
- `uni:build` returns the exit code of the failed command. It always returned 0 before, so a CI job with a broken build, which used to pass, now fails.

### Fixed
- `uni:install` deleted `vendor` and `composer.lock` of a package before resolving its dependencies, so a failed installation (e.g. a version blocked by a security advisory) left the package without `vendor`. They are now restored if the installation fails or times out.
- `uni:update`: the rollback ran `uni:install` for the whole monorepo, which could leave packages without `vendor`. Now only the shared `vendor` is synced with the restored lock, and the `vendor` of packages is restored from the backup.
- `COMPOSER_NO_SECURITY_BLOCKING` and `COMPOSER_NO_BLOCKING` were ignored when the plugin refreshed the monorepo lock.
- A timeout of one package installation aborted the whole command; it is now reported as a failure of that package.
- A backup left by an interrupted command was deleted on the next run even if it was the only copy; it is now restored.

## [2.2.0] - 2026-11-05

### Added
- Monorepo-wide constraints: the `require`, `require-dev` and `conflict` sections of the root `composer.json` are applied when the monorepo `composer.lock` is resolved. A root `conflict` raises the minimum version of a transitive dependency without adding it to any package. Packages that no longer satisfy the root constraints are updated automatically on the next install.
- Standard Composer commands in the monorepo root work on the monorepo: `composer install` installs the shared `vendor` (syncing local package changes to the lock first), `composer update` updates the monorepo lock, `composer require` / `composer remove` edit the root `require` section, `show` / `why` / `why-not` / `audit` report on the monorepo.
- `uni:update`: `--root` and `--conflict` options write the constraint to the root `require` or `conflict` section. For a package that no local package requires (e.g. a transitive dependency), the command asks where to write the constraint instead of failing; an existing root entry is always updated.
- `uni:update` and `uni:version` back up the monorepo `composer.lock` (and `uni:update` the root `composer.json`) and restore them on rollback.

### Changed
- `uni:update` for a package that is not a local one refreshes the monorepo lock with `composer install` in the monorepo root instead of reinstalling every local package; only the affected packages are reinstalled afterwards.
- Commands are detected by their resolved name (`PRE_COMMAND_RUN`) in the monorepo root, so abbreviations (`upd`) and options before the command name work.
- A changed lock hash with all locked versions still valid now rewrites the lock once instead of reinstalling the monorepo on every command.

### Fixed
- `composer update` in the monorepo root resolved the root as an empty project and removed all packages from the lock. If the monorepo cannot be loaded (e.g. an invalid `composer.json` of a local package), commands in the root now stop with an error instead (except `uni:doctor`, `config`, `about`, `run-script`, `exec`).
- `uni:update` returned exit code 0 when the update failed and was rolled back.
- `uni:update` with several packages reused the dependents of the previous package, and a package without local dependents was processed with an empty change set instead of being reported.
- `post-update-scripts` ran only for the last affected package; the other packages were reported as `Ok` without running.
- The monorepo root was not detected when its `composer.json` had a `name`.

## [2.1.1] - 2026-11-05

### Added
- `CHANGELOG.md`.

### Fixed
- `uni:split`: `remote-tag-prefix` set in the root `composer.json` (`extra.uni-split`) was ignored; only the per-package setting worked.
- Documentation: broken links, incorrect `uni:why-not` usage example, and missing or outdated details for `uni:why`, `uni:namespace`, `uni:version`, `uni:update`, `uni:install`, `uni:build`, `uni:doctor`, `uni:show` and `uni:split`.

## [2.1.0] - 2026-11-05

### Changed
- `uni:version` and `uni:update`: before reinstalling dependent packages, their `vendor` directory and `composer.lock` are now moved to a backup and fully restored on rollback (previously only `composer.lock` was copied and the packages were reinstalled during rollback).
- `FileBackup` supports moving files and directories to the backup (`addMove()`) in addition to copying files.

### Removed
- Reinstalling packages on rollback in `InstallAction`; the backup restores the previous `vendor` state instead.

## [2.0.1] - 2026-09-11

### Fixed
- `uni:doctor`: plugin version is now read from the global Composer `installed.php` instead of `InstalledVersions`.
- `uni:doctor`: package directories are scanned recursively, so nested path patterns (e.g. `./apps/*/packages/*`) are validated correctly; `vendor`, `node_modules` and hidden directories are skipped.
- `uni:doctor`: an empty or invalid `repositories` section is reported as a config error.
- `uni:doctor`: the monorepo is reported as not initialized when either `composer.lock` or `vendor` is missing (previously only when both were missing).
- Internal `local/unicorn` metapackage now has an explicit version, fixing calls from directories without `composer.json`.
- Local repository is no longer cached between calls, so it reflects the current state of packages.

## [2.0.0] - 2026-07-07

### Added
- `uni:split` command: splits local packages into separate read-only repositories using `splitsh-lite` (downloaded automatically). Configured via `extra.uni-split` (`remote-pattern`, `remote-branch`, `remote-tag-prefix`) globally or per package; `"uni-split": false` disables splitting for a package.
- `uni:doctor` command: diagnoses the monorepo setup (plugin version, root config, package directories against path patterns, initialization state, orphaned dependencies). Available even when the plugin fails to initialize.
- Command aliases: `uni:i` for `uni:install`, `uni:info` for `uni:show`.
- `uni:server`: port can be set via the `UNI_SERVER_PORT` environment variable (default `8067`); a process already listening on the port is stopped before start.
- Support for `minimum-stability` and `prefer-stable` from the root config; `uni:build` passes the stability to `composer create-project`.
- Plugin initialization errors are caught and printed instead of breaking Composer.
- Integration test suite (PHPUnit) with a demo monorepo as a git submodule (`tests/Fixtures/demo`).
- Documentation in `docs/`: getting started, workflow, commands, monorepo split.

### Changed
- **BREAKING:** the monorepo root is now configured by a `composer.json` with `"type": "monorepo"` instead of `unicorn.json`.
- **BREAKING:** the shared vendor directory is renamed from `uni_vendor` to `vendor`, and the lock file from `unicorn.lock` to `composer.lock`.
- `uni:build`: shell arguments are escaped; unknown package error message clarified.
- Web UI can be run from the plugin source checkout (falls back to the local `vendor/autoload.php`).
- Commands declare return types compatible with newer Symfony Console versions.

## [1.9.0] - 2025-10-10

### Changed
- `uni:version` reinstalls dependent packages sequentially with a progress bar instead of in parallel.
- Script and install errors now print combined stdout/stderr output.

## [1.8.0] - 2025-02-17

### Fixed
- Packages required only in `require-dev` of local packages are now updated when the locked version no longer matches the constraint.

### Changed
- Web UI: long lists of dependents and requirements on the package page are scrollable.

## [1.7.0] - 2024-11-15

### Changed
- `require-dev` dependencies are merged into requirements only for local (path) packages, not for third-party ones.

## [1.6.1] - 2024-10-21

### Fixed
- Freshness detection now also compares installed package versions with the lock file, so changed versions trigger an update.
- Error when the lock file does not exist yet.

## [1.6.0] - 2023-12-27

### Added
- `uni:build` options: `--force` / `-f` (remove the target directory if it exists), `--env` / `-e` (set environment variables, repeatable) and `--env-file` (load variables from a file).

## [1.5.3] - 2023-12-22

### Changed
- Minimum PHP version raised from 7.4 to 8.0.

### Fixed
- Packages are updated when the vendor directory is missing but the lock file exists.

## [1.5.2] - 2023-11-22

### Fixed
- New packages that are in the lock file but not installed (e.g. after pulling changes) are now detected and installed.
- Installed versions are read from `installed.php` instead of `installed.json`.

### Added
- Freshness state is printed in very verbose mode (`-vv`).

## [1.5.1] - 2023-11-17

### Fixed
- Redundant update on install: non-path packages are no longer treated as removed local packages.

## [1.5.0] - 2023-10-27

First tagged release.

### Added
- Composer plugin that manages a monorepo of PHP packages with a shared dependency set, configured by `unicorn.json`.
- Commands: `uni:install`, `uni:update`, `uni:version`, `uni:run`, `uni:build`, `uni:show`, `uni:why`, `uni:why-not`, `uni:namespace`, `uni:server` (web UI with dependency diagrams).

[Unreleased]: https://github.com/SteadyUA/unicorn/compare/v2.4.1...HEAD
[2.4.1]: https://github.com/SteadyUA/unicorn/compare/v2.4.0...v2.4.1
[2.4.0]: https://github.com/SteadyUA/unicorn/compare/v2.3.1...v2.4.0
[2.3.1]: https://github.com/SteadyUA/unicorn/compare/v2.3.0...v2.3.1
[2.3.0]: https://github.com/SteadyUA/unicorn/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/SteadyUA/unicorn/compare/v2.1.1...v2.2.0
[2.1.1]: https://github.com/SteadyUA/unicorn/compare/v2.1.0...v2.1.1
[2.1.0]: https://github.com/SteadyUA/unicorn/compare/v2.0.1...v2.1.0
[2.0.1]: https://github.com/SteadyUA/unicorn/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/SteadyUA/unicorn/compare/v1.9.0...v2.0.0
[1.9.0]: https://github.com/SteadyUA/unicorn/compare/v1.8.0...v1.9.0
[1.8.0]: https://github.com/SteadyUA/unicorn/compare/v1.7.0...v1.8.0
[1.7.0]: https://github.com/SteadyUA/unicorn/compare/v1.6.1...v1.7.0
[1.6.1]: https://github.com/SteadyUA/unicorn/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/SteadyUA/unicorn/compare/v1.5.3...v1.6.0
[1.5.3]: https://github.com/SteadyUA/unicorn/compare/v1.5.2...v1.5.3
[1.5.2]: https://github.com/SteadyUA/unicorn/compare/v1.5.1...v1.5.2
[1.5.1]: https://github.com/SteadyUA/unicorn/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/SteadyUA/unicorn/releases/tag/v1.5.0
