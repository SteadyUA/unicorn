# Getting Started

The `steady-ua/unicorn` plugin is designed to manage PHP monorepos seamlessly as a native Composer v2 plugin. It completely eliminates the need to manually declare local `path` repositories in every package's `composer.json` and ensures dependency versions remain consistent across your entire project.

## Installation

Because Unicorn intercepts and extends global Composer behavior for local path resolution, it must be installed globally. It requires Composer `2.3` or later and PHP `>=8.0`.

*(Note: Windows operating systems are currently not supported).*

```bash
# Optional: Pre-approve the plugin to avoid interactive prompts in CI/CD environments
composer global config allow-plugins.steady-ua/unicorn true

composer global require steady-ua/unicorn
```

> **Note for Composer 2.8+**: If you frequently run commands inside monorepo subdirectories that lack their own `composer.json`, Composer may prompt you with `"No composer.json in current directory, do you want to use the one at /path/to/parent?"`. You can disable this prompt and default to the global installation by running:
> ```bash
> composer config -g use-parent-dir false
> ```

## The Configuration File (`composer.json`)

To turn any directory into a Unicorn-powered monorepo, you simply place a `composer.json` file in the root directory. \
This file dictates where Unicorn should look for local packages. It must have `"type": "monorepo"`.

### Example `composer.json`

```json
{
    "type": "monorepo",
    "repositories": [
        {
            "type": "path",
            "url": "./apps/*"
        },
        {
            "type": "path",
            "url": "./packages/*"
        }
    ]
}
```

The `"repositories"` block uses standard Composer syntax. The folder structure is highly flexible:
- You can specify exact paths for individual applications or packages (e.g., `"url": "./my-app"`).
- By using a single wildcard (`*`), you can tell Unicorn to scan a directory for packages (e.g., `"url": "./apps/*"`).
- You can use nested wildcards for deeper grouping by feature or context. For example, using `"url": "./packages/*/*"`, you could place payment-related packages inside `packages/billing/` and delivery-related packages inside `packages/shipment/`.
- You can also configure other types of Composer repositories (e.g., `vcs`, `composer` for private registries). However, packages loaded from these remote repositories are treated strictly as standard third-party dependencies, not as local monorepo packages.

As this is simply a monorepo root description, fields like `name` and `description` are not needed. The `require`, `require-dev` and `conflict` sections are optional: they define constraints for the whole monorepo (see [Monorepo-wide Constraints](#monorepo-wide-constraints)).

### Typical Directory Structure

A recommended monorepo structure looks like this:

> **Important**: Every local package in the monorepo must use semantic versioning. This means each package's `composer.json` must contain a `"version"` field (e.g., `"version": "1.0.0"`).

```text
my-monorepo/
├── composer.json         # Monorepo configuration
├── apps/                 # Root applications (e.g., Web, API, Workers)
│   ├── web/
│   │   └── composer.json
│   └── worker/
│       └── composer.json
└── packages/             # Shared local dependencies
    ├── database/
    │   └── composer.json
    └── logger/
        └── composer.json
```

> **Tip**: You can explore a fully configured example in the [Unicorn Demo Repository](https://github.com/SteadyUA/unicorn-demo).

## First Installation

Once your root `composer.json` is set up and your packages are in place, simply run:

```bash
composer uni:install
```
*(You can also use the shorter alias: `composer uni:i`)*

Unicorn will:
1. Scan the configured paths for local packages.
2. Resolve the global dependency tree using Composer's native SAT solver (preventing version conflicts).
3. Download third-party libraries into a shared `vendor/` directory at the root (to save disk space and time).
4. Symlink the required libraries back into the individual `vendor/` folders of each package, ensuring **strict autoloader isolation**.

To install only the shared root `vendor/` (without the package-level `vendor/` folders), run the standard `composer install` in the monorepo root (see [Composer Commands in the Monorepo Root](#composer-commands-in-the-monorepo-root)).

## Version Control (Git) Recommendations

- The root `composer.lock` file **should** be kept under version control (e.g., Git).
- The root `vendor` directory, just like package-level `vendor` directories, **should be excluded** (added to `.gitignore`).
- The generated package-level `composer.lock` files **should also be excluded**.

**Example .gitignore:**
```text
vendor/
composer.lock
!/composer.lock
vendor*.bak/
composer.lock*.bak
```

The `*.bak` entries are temporary backups made by `uni:install`, `uni:update` and `uni:version`. They can only be left behind by an interrupted command.

## Troubleshooting

If initialization fails with **Initialization error**, it usually means one of your local packages has an invalid `composer.json` file. Run `composer uni:doctor` to diagnose the exact state of your monorepo and pinpoint the issue. In the monorepo root, the command stops with this error instead of running against an incomplete dependency tree; `uni:doctor`, `config`, `about`, `run-script` and `exec` still work.

If you encounter a **Dependency error**, carefully read the error output. If it states that a package version is `dev-main` (or `[dev-main]`), this means that the package is missing its `"version"` field in `composer.json`. Remember that every local package in the monorepo must have an explicitly defined version.

## Monorepo-wide Constraints

The root `composer.json` can contain the standard `require`, `require-dev` and `conflict` sections. They apply to the whole monorepo without belonging to any local package:

```json
{
    "type": "monorepo",
    "repositories": [
        { "type": "path", "url": "./packages/*" }
    ],
    "conflict": {
        "symfony/filesystem": "<7.4.23"
    }
}
```

- **`conflict`** forbids versions without making the package a dependency. This is the way to raise the floor of a **transitive** dependency, e.g. after a security advisory: here `symfony/filesystem` is required only by `symfony/config`, and no local package should require it just to set a minimum version.
- **`require`** / **`require-dev`** add a dependency of the monorepo itself: the package is installed into the root `vendor/` even if no local package uses it. A constraint for a package that local packages also require is combined with theirs.

The constraints are taken into account when the monorepo `composer.lock` is resolved. Packages that no longer satisfy them are updated automatically on the next `uni:install`, `composer install` in a package or in the root. Package-level installs and `uni:build` only see the versions from the monorepo lock, so they get the same versions without extra configuration. Packages published with `uni:split` and installed outside the monorepo are not affected.

The easiest way to add or change such a constraint is `uni:update` with the `--conflict` or `--root` option (see [`uni:update`](./03-commands.md#composer-uniupdate-options-packages)), or the standard `composer require` in the monorepo root.

## Security Advisories and Dependency Policy

Composer 2.9+ refuses to resolve versions affected by security advisories. In the monorepo this check is made when the monorepo `composer.lock` is resolved:

- A version that is already in the lock is installed even if an advisory is published for it later. This is how `composer install` works with any lock file, and it applies to `uni:install`, `uni:build` and `composer install` in a local package.
- A new or updated dependency is blocked if the version is affected. The lock is not changed.

> **Important**: `uni:install` and `uni:build` do not fail because of advisories for locked versions. To control them in CI, run `composer audit` in the monorepo root as a separate step.

Update the affected package if possible. If an exception is needed, keep it in the root `composer.json`. Its `config.policy` (Composer 2.10+) applies to the monorepo lock, to every local package and to `uni:build`:

```json
{
    "type": "monorepo",
    "config": {
        "policy": {
            "advisories": {
                "ignore-id": ["PKSA-b567-hr8h-6y87"]
            }
        }
    }
}
```

- The root `policy` replaces the `policy` of a local package. The global Composer configuration (`COMPOSER_HOME/config.json`) still applies underneath.
- The older `config.audit` section is inherited as well, but its `ignore` list is added to the one of the package.
- Without these sections in the root, every package uses its own configuration, but advisories block only according to the root and global configuration.
- Environment variables have the highest priority: `COMPOSER_POLICY_ADVISORIES_BLOCK=0` turns off blocking by advisories only, `COMPOSER_NO_SECURITY_BLOCKING=1` turns off all blocking. Use them for emergencies, not as a permanent setup.
- Composer 2.9 also blocks insecure versions but has no `policy`: use `config.audit.ignore` there.

An ignored advisory is not reported by `composer audit` either. To allow the version but keep the advisory in the audit report, use `"ignore-id": { "PKSA-b567-hr8h-6y87": { "on-audit": false } }`. See the Composer documentation for all `policy` options.

## Composer Commands in the Monorepo Root

Standard Composer commands executed in the monorepo root work on the monorepo itself: on the shared `vendor/` directory and the root `composer.lock` with all local packages.

- `composer install` installs the shared `vendor/`. Changes in local packages' `composer.json` files are synced to the lock first, like with `uni:install`.
- `composer update [<packages>]` updates the monorepo lock (e.g. `composer update symfony/filesystem`). All standard options work, including `--dry-run` and `--with-all-dependencies`.
- `composer require` / `composer remove` edit the root `require` section (see [Monorepo-wide Constraints](#monorepo-wide-constraints)).
- `composer show`, `why`, `why-not` and `audit` report on the monorepo dependencies.

> **Warning**: With `--no-plugins` Composer does not load Unicorn and treats the root `composer.json` as an empty project: `composer update --no-plugins` in the root would remove all packages from the lock. Do not disable plugins in the monorepo root.

## Additional Configuration Options

Unicorn supports specific configuration options defined in the `extra` block of the root `composer.json`:

```json
{
    "type": "monorepo",
    "repositories": [
        { "type": "path", "url": "./packages/*" }
    ],
    "extra": {
        "build-install-options": "--no-dev --optimize-autoloader",
        "post-update-scripts": [
            "test",
            "lint"
        ],
        "uni-split": {
            "remote-pattern": "https://github.com/my-org/{name}.git"
        }
    }
}
```

- **`build-install-options`**: A string containing additional flags passed to Composer during the `uni:build` command (e.g., `--no-dev --optimize-autoloader`).
- **`post-update-scripts`**: An array of script names that will be automatically executed after a successful `uni:update` or `uni:version` for the affected packages. Note that a script will only run in an affected package if that package has the script defined in its own `composer.json`. It is recommended to use consistent script names (e.g., `"test"`, `"lint"`) across all your packages.
- **`uni-split`**: Configuration for automating the split of your local packages into read-only remote repositories. See the [Monorepo Split Guide](./04-monorepo-split.md) for full details.

Next, read about the [Daily Workflow](./02-workflow.md) to learn how to manage dependencies during development.