# Commands Reference

All Unicorn commands are prefixed with `uni:` and can be executed via the standard `composer` CLI.

> **Tip**: You can use the standard Composer `-d` or `--working-dir` option with any command to specify the working directory without needing to `cd` into it (e.g., `composer uni:run test -d packages/logger`). This is especially useful for automation scripts.

---

### `composer uni:install [<packages>...]`
*(Alias: `composer uni:i`)*

Initializes or restores the monorepo dependencies.
- If called without parameters and the global `vendor` directory does not exist, it installs all dependencies for the entire monorepo.
- If the global `vendor` directory exists, it verifies the consistency of package requirements against `composer.lock`.
- If a list of local packages is provided, it behaves like running `composer install` inside each of those packages. Use `self` to refer to the package in the current directory.
- The `vendor` directory and `composer.lock` of every package are backed up before the installation starts. If the installation of any package fails or times out, all packages are restored, so the monorepo keeps working with the previous dependencies. The command still returns an error.
- While the command runs, the packages have no `vendor` directory. If the command is interrupted (Ctrl+C, a killed CI job), run `composer uni:install` without arguments: it restores or reinstalls every package. `uni:doctor` reports the backups left behind.
- `uni:install`, `uni:update` and `uni:version` cannot run at the same time in one monorepo, a second one fails right away. This also applies to a script that calls one of them while another is running. On Windows this check is not available, do not run them at the same time.
- Runs the [`post-uni-install`](#hook-post-uni-install) script of the reinstalled packages after a successful installation.

> **Important**: You should run this command every time you pull code changes during development (e.g., after `git pull`) to ensure that all local dependencies are properly symlinked and the dependencies tree is updated.

**Example:**
```bash
composer uni:install
```

#### Hook: `post-uni-install`

A script with this name in the `composer.json` of a local package runs in the package directory once `uni:install`, `uni:update` or `uni:version` has successfully reinstalled the package. It is meant for long-running processes (a server, queue workers) that load the autoloader once at startup and must be restarted with the new `vendor`.

- It runs after the whole command has succeeded: all packages are installed, `post-update-scripts` have passed and the backups are removed. The `vendor` directory is complete and final.
- It does not run if the command fails and the changes are rolled back, so a rollback needs no restart.
- It runs only in the packages the command has reinstalled.
- If it fails, the installation is kept and the command returns an error.

For example, touch a file a file watcher reacts to:

```json
{
    "scripts": {
        "post-uni-install": "touch var/.restart"
    }
}
```

```bash
# the directory of the file is watched, it is not replaced during the installation
inotifywait -m -e attrib,close_write --format '%f' var | while read -r file; do
    [ "$file" = .restart ] && systemctl restart my-app
done
```

Do not watch `vendor` itself: the installation replaces the directory, and a watch on it is lost.

---

### `composer uni:update [options] <packages>...`
Updates the specified packages across all dependents in the monorepo.
- Supports changing constraints on the fly: e.g., `composer uni:update "foo/bar:^1.0"`, `composer uni:update foo/bar=^1.0` or `composer uni:update "foo/bar ^1.0"`.
- If no constraint is given, the constraint is set to the minor version of the currently locked package (e.g., locked `1.4.2` becomes `^1.4`).
- Use `self` to refer to the package in the current directory.
- If the package is already listed in the `require`, `require-dev` or `conflict` section of the root `composer.json` (see [Monorepo-wide Constraints](01-getting-started.md#monorepo-wide-constraints)), the constraint is updated there as well.
- If no local package requires the given package (e.g., it is a transitive dependency), the command asks whether to add the constraint to the root `require` or `conflict` section. In non-interactive mode (`-n`) it fails unless `--root` or `--conflict` is given.
- After the `composer.json` files are changed, the monorepo lock is updated and the affected packages, including the ones that use the package transitively, are reinstalled.
- Edits files safely: the changed `composer.json` files, the monorepo `composer.lock`, and the `vendor` and `composer.lock` of the reinstalled packages are restored if the update fails.
- Executes scripts defined in `post-update-scripts` (in the root `composer.json`) after a successful update. See [Additional Configuration Options](01-getting-started.md#additional-configuration-options) for an example.
- Runs the [`post-uni-install`](#hook-post-uni-install) script of the reinstalled packages after a successful update.

**Options:**
- `--root`: Also write the constraint to the `require` section of the root `composer.json`, without asking. A package that is not installed yet can be added this way (a constraint is required).
- `--conflict`: Write the constraint to the `conflict` section of the root `composer.json` instead. The lower bound of the constraint becomes the conflict: `^7.4.23` is written as `<7.4.23`, so older versions are forbidden while the package does not become a dependency. Constraints without a lower bound (e.g. `<3.0`) are rejected.

**Examples:**
```bash
composer uni:update "guzzlehttp/guzzle ^7.0"

# raise the minimum version of a transitive dependency for the whole monorepo
composer uni:update --conflict "symfony/filesystem:^7.4.23"
```

---

### `composer uni:run [options] <script>...`
Executes the given script for packages that depend on the current target package. Essential for Smart CI pipelines to test downstream impacts.

**Example:**
```bash
composer uni:run test
```

By default, scripts are run **only** for immediate dependents.
For example, given the dependency chain: `application` -> `package A` -> `package B` -> `our target package`:
- Running `uni:run test` inside `our target package` will execute the script **only for `package B`**.

**Options:**
- `-s, --self`: Also run the script for the current target package itself (e.g., runs for `package B` AND `our target package`). Standard practice assumes you run `composer run ...` for the target package directly, hence it's excluded by default.
- `-r, --recursive`: Recursively resolve and run the script for all dependents up to the root (e.g., runs for `application`, `package A`, and `package B`).
- `-a, --all`: Run the script for *all* local packages in the monorepo, regardless of the dependency tree.
- `-l, --list`: List all available scripts.

---

### `composer uni:build [options] <package> <directory>`
Prepares a package for production deployment.
- **`<package>`**: The name of the local package you want to build (e.g., `my-org/web`).
- **`<directory>`**: The target directory where the built application will be placed (e.g., `./dist/web`).
- Copies all required packages (both third-party and local) into the specified `<directory>` instead of symlinking them, and automatically performs a `composer install`.
- **Options:**
  - `-f, --force`: Removes the target directory if it already exists before building.
  - `--env-file`: Path to a file (INI / `.env` format) containing environment variables to load during the build process.
  - `-e, --env`: Pass environment variables directly as key=value pairs (e.g., `--env=APP_ENV=prod`). Can be specified multiple times.
- You can pass additional install flags (like `--no-dev --optimize-autoloader`) via the `build-install-options` config in the root `composer.json` (see [Additional Configuration Options](./01-getting-started.md#additional-configuration-options) for an example).

**Example:**
```bash
composer uni:build my-org/web ./dist/web
```

---

### `composer uni:split`
Splits local monorepo packages into their own independent remote Git repositories.
- Essential for mirroring packages to read-only repositories (like `github.com/my-org/logger`).
- Automatically handles Git history extraction and tag pushing.

For a full setup guide, see [Monorepo Split](04-monorepo-split.md).

---

### `composer uni:doctor`
Diagnoses the state of the monorepo and detects configuration issues.
- Validates the root `composer.json` configuration.
- Checks all local package directories for valid `composer.json` files and proper placement.
- Verifies if the monorepo is initialized properly.
- Reports backups (`*.bak`) left by an interrupted `uni:install`, `uni:update` or `uni:version`, and how to recover from each of them.
- Scans for orphaned dependencies (local packages that are not required by any other package; packages of type `project` are skipped).

Unlike other commands, `uni:doctor` is available even when the plugin fails to initialize, so you can use it to diagnose an **Initialization error**.

---

### `composer uni:server`
Spins up a local HTTP web server (default port `8067`) to visually explore the monorepo's dependency graph. Uses Mermaid JS to render interactive architectural diagrams. You can customize the port by setting the `UNI_SERVER_PORT` environment variable.

The server allows analyzing package dependencies and provides two main views depending on where the command is executed:

#### 1. Package List View (running outside a package)
When the server is launched from the root or outside a specific package directory, it displays a comprehensive package list:

![Package List](img/server-package-list.jpg)

- Includes **sorting and search** capabilities.
- By default, **third-party and dev-dependencies are hidden** to keep the list clean.
- A **filter in the top right corner** allows you to customize which packages are displayed.

#### 2. Package Details View (running inside a local package)
When the server is launched from within a local package directory, it focuses on that specific package:

![Package Details](img/server-package.jpg)

- Displays **author information**.
- Lists **dependents** (packages that depend on the current one).
- Lists **requirements** (packages the current package depends on).
- Features an **interactive diagram** at the bottom for navigating between packages.

The interactive diagram shows only *direct* dependencies by default. For deeper analysis, you can click the following links:
- **Dependents from above**: Renders a full dependency tree from the top down to the target package.
- **Requirements to the very bottom**: Renders a diagram of all dependencies all the way down from the target package.

---

### `composer uni:version [ major | minor | patch ]`
Bumps the version of the current package and automatically updates the requirement constraint in all packages that depend on it.
- Must be run inside a local package directory.
- The bump type defaults to `patch`.
- Asks for confirmation before applying changes (use `-n` / `--no-interaction` to accept automatically).

This command will:
1. Bump the version inside the target package's `composer.json`.
2. Find all packages in the monorepo whose constraints for the target package no longer match the new version.
3. Automatically update their `require` statements to match the new version (e.g., to `"^2.0"`).
4. Perform a test installation to ensure the monorepo remains stable.
5. Execute any scripts defined in `post-update-scripts` for the affected packages.
6. Automatically roll back all version changes if any installation or script execution errors occur.
7. Run the [`post-uni-install`](#hook-post-uni-install) script of the reinstalled packages.

---

> **Note**: The `uni:why`, `uni:why-not`, and `uni:show` commands are based on the built-in Composer commands (`why`, `why-not`, and `show`). Therefore, they fully support all standard options and flags of their parent commands.

### `composer uni:why [options] [<package>]`
Shows which packages in the monorepo cause the given package to be installed (upstream dependents).
- If `<package>` is omitted, the package in the current directory is used.
- `-r, --recursive`: Recursively resolve up to the root packages.
- `-t, --tree`: Print the results as a nested tree.

---

### `composer uni:why-not [options] <package> <version>`
Shows which packages prevent the given package from being installed or updated to a specific version due to conflicts.
- Supports the same `-r` and `-t` options as `uni:why`.

**Example:**
```bash
composer uni:why-not guzzlehttp/guzzle ^7.0
```

---

### `composer uni:show`
*(Alias: `composer uni:info`)*

Displays detailed information about the installed packages in the monorepo.

---

### `composer uni:namespace <pattern>...`
Finds packages by their PSR-4 namespace. Each pattern is a case-insensitive shell wildcard matched against the `autoload.psr-4` namespaces of all installed packages (local and third-party). Prints the matching namespace, package name and path (or source URL).

**Example:**
```bash
composer uni:namespace 'MyOrg\Logger*'
```
