<?php

namespace SteadyUa\Unicorn\Command;

use Composer\InstalledVersions;
use Composer\Json\JsonFile;
use Composer\Command\BaseCommand;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Loader\ValidatingArrayLoader;
use Composer\Package\Version\VersionParser;
use SteadyUa\Unicorn\MonorepoLock;
use SteadyUa\Unicorn\Provider;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use DirectoryIterator;
use Seld\JsonLint\ParsingException;

class DoctorCommand extends BaseCommand
{
    private Provider $provider;

    public function __construct(Provider $provider)
    {
        $this->provider = $provider;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('uni:doctor')
             ->setDescription('Diagnoses the state of the monorepo.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $version = 'source/dev';
        $pluginRoot = \dirname(__DIR__, 2);
        $installedPhpPath = \dirname($pluginRoot, 2) . '/composer/installed.php';
        if (file_exists($installedPhpPath)) {
            $installedData = require $installedPhpPath;
            if (isset($installedData['versions']['steady-ua/unicorn']['pretty_version'])) {
                $version = $installedData['versions']['steady-ua/unicorn']['pretty_version'];
            }
        }
        $output->writeln("<info>Plugin Version:</info> $version");

        if (!$this->provider->isActive()) {
            $output->writeln("\n<error>Monorepo root not found.</error>");
            $output->writeln("Could not find a composer.json with type=monorepo in the current or parent directories.");
            return self::SUCCESS;
        }

        $root = $this->provider->getDir();
        $output->writeln("<info>Monorepo Root:</info> $root");

        $jsonPath = $this->provider->unicornJsonFile();
        $json = new JsonFile($jsonPath);
        $queue = [];
        try {
            $config = $json->read();
            $repos = $config['repositories'] ?? [];
            if (empty($repos)) {
                throw new \Exception("repositories is empty.");
            }
            $globs = [];
            $pathPackageCounts = [];
            foreach ($repos as $repo) {
                if (isset($repo['type']) && $repo['type'] === 'path' && isset($repo['url'])) {
                    $url = $repo['url'];
                    // strip only the "./" prefix: ltrim() would also eat the dot of "./.tools"
                    $relUrl = rtrim(preg_replace('#^(\./)+#', '', $url), '/');
                    $top = explode('/', $relUrl)[0];
                    if ($top === '' || $top === '.' || $top === '..' || strpbrk($top, '*?[{\\') !== false) {
                        throw new \Exception("Invalid path repository url: $url");
                    }
                    $globs[$url] = $root . '/' . $relUrl;
                    $pathPackageCounts[$url] = 0;
                    if (is_dir($root . '/' . $top)) {
                        $queue[$root . '/' . $top] = $root . '/' . $top;
                    } else {
                        $output->writeln("<comment>Warning:</comment> directory <comment>./$top</comment> of path repository <comment>$url</comment> does not exist.");
                    }
                }
            }
            $output->writeln("<info>Config:</info> monorepo root composer.json is valid.");
        } catch (\Exception $e) {
            $output->writeln("\n<error>monorepo root composer.json is invalid: " . $e->getMessage() . "</error>");
            return self::FAILURE;
        }

        $output->writeln("\n<info>Checking package directories...</info>");
        $validPackages = 0;
        $notStable = $this->provider->getMinimumStability() !== 'stable';
        
        while (!empty($queue)) {
            $itemPath = array_pop($queue);
            $relPath = ltrim(str_replace($root, '', $itemPath), '/');

            // Find if this directory matches any of the glob patterns
            $matchedUrl = null;
            foreach ($globs as $url => $globStr) {
                if (fnmatch($globStr, $itemPath, FNM_PATHNAME)) {
                    $matchedUrl = $url;
                    break;
                }
            }

            $composerJsonFile = $itemPath . '/composer.json';
            $hasComposerJson = file_exists($composerJsonFile);

            $shouldRecurse = true;

            if ($matchedUrl === null) {
                // 2.1: Doesn't match glob, but has composer.json -> Misplaced Directory
                if ($hasComposerJson) {
                    $output->writeln("  <error>Misplaced Directory:</error> Directory <comment>./$relPath</comment> does not match any package glob pattern.");
                    $shouldRecurse = false; // Found a package (even if misplaced), no need to go deeper
                }
            } else {
                // Matches glob
                if (!$hasComposerJson) {
                    // 2.2.1: Matches glob but no composer.json
                    $output->writeln("  <error>Invalid Package:</error> Directory <comment>./$relPath</comment> matches glob but has no composer.json.");
                    $shouldRecurse = false; // Matches the intended depth, but invalid. Stop here.
                } else {
                    // 2.2.2: Matches glob and has composer.json -> validate
                    try {
                        $jsonFile = new JsonFile($composerJsonFile);
                        $jsonData = $jsonFile->read();
                        
                        // Inject dummy version if missing, as path repos do this dynamically
                        if (!isset($jsonData['version']) && $notStable) {
                            $jsonData['version'] = '1.0.0';
                        }

                        $loader = new ValidatingArrayLoader(
                            new ArrayLoader(new VersionParser()),
                            true, // strictName
                            null,
                            ValidatingArrayLoader::CHECK_ALL
                        );
                        $loader->load($jsonData);

                        $pathPackageCounts[$matchedUrl]++;
                        $validPackages++;
                    } catch (ParsingException $e) {
                        $output->writeln("  <error>Invalid Package:</error> Directory <comment>./$relPath</comment> has an invalid composer.json: " . $e->getMessage());
                    } catch (\Exception $e) {
                        $output->writeln("  <error>Invalid Package:</error> Directory <comment>./$relPath</comment> failed validation:");
                        $errors = explode("\n", $e->getMessage());
                        foreach ($errors as $errorLine) {
                            $errorLine = trim($errorLine);
                            if ($errorLine === 'Invalid package information:' || $errorLine === '') {
                                continue;
                            }
                            $output->writeln("    - " . $errorLine);
                        }
                    }
                    
                    $shouldRecurse = false; // Valid package found, no need to go deeper
                }
            }

            if ($shouldRecurse) {
                foreach (new \DirectoryIterator($itemPath) as $item) {
                    if ($item->isDot() || !$item->isDir()) {
                        continue;
                    }
                    $name = $item->getFilename();
                    // Ignore vendor (and its backups), node_modules, and hidden directories
                    if ($name === 'vendor' || preg_match('/^vendor\..*bak$/', $name) || $name === 'node_modules' || str_starts_with($name, '.')) {
                        continue;
                    }
                    $queue[] = $item->getPathname();
                }
            }
        }

        foreach ($pathPackageCounts as $url => $count) {
            $output->writeln("  Path <comment>$url</comment>: Found $count valid packages.");
        }

        $this->checkBackups($root, $output);

        $output->writeln("\n<info>Checking initialization...</info>");
        if (!file_exists($root . '/composer.lock') || !is_dir($root . '/vendor')) {
            $output->writeln("  <error>Not initialized.</error> Run <comment>uni:install</comment> to initialize the monorepo.");
            return self::SUCCESS;
        }
        $output->writeln("  Initialized properly.");

        $output->writeln("\n<info>Checking for orphaned dependencies...</info>");
        try {
            $localRepo = $this->provider->localRepo();
            $orphans = [];

            foreach ($localRepo->getPackages() as $package) {
                if ($package->getType() === 'project') {
                    continue;
                }

                $dependents = $this->provider->getDepends($package);
                if (empty($dependents)) {
                    $pathUtil = new \SteadyUa\Unicorn\PathUtil($root);
                    $absolutePath = realpath($package->getDistUrl());
                    $relPath = $absolutePath ? $pathUtil->relative($absolutePath) : $package->getDistUrl();
                    $orphans[] = [
                        'name' => $package->getName(),
                        'path' => $relPath
                    ];
                }
            }

            if (empty($orphans)) {
                $output->writeln("  No orphaned libraries found.");
            } else {
                foreach ($orphans as $orphan) {
                    $output->writeln("  <error>Orphan found:</error> Package <comment>{$orphan['name']}</comment> at <comment>./{$orphan['path']}</comment> is not required by any other local package.");
                }
            }
        } catch (\Throwable $e) {
            $output->writeln("  <error>Error loading local packages:</error> " . $e->getMessage());
            $output->writeln("  Cannot perform orphan dependency check until all composer.json files are valid.");
        }

        return self::SUCCESS;
    }

    /**
     * Backups are left by an interrupted uni:install, uni:update or uni:version.
     */
    private function checkBackups(string $root, OutputInterface $output): void
    {
        $output->writeln("\n<info>Checking for leftover backups...</info>");
        try {
            if ((new MonorepoLock($root))->isLocked()) {
                $output->writeln("  Skipped: another unicorn command is changing the monorepo.");
                return;
            }
        } catch (\Throwable $e) {
            $output->writeln("  <error>Cannot check the lock:</error> " . $e->getMessage());
        }

        $dirs = [$root];
        try {
            foreach ($this->provider->localRepo()->getPackages() as $package) {
                $dirs[] = realpath($package->getDistUrl()) ?: $package->getDistUrl();
            }
        } catch (\Throwable $e) {
            $output->writeln("  <error>Error loading local packages:</error> only the monorepo root is checked.");
        }

        $pathUtil = new \SteadyUa\Unicorn\PathUtil($root);
        $advice = [];
        foreach (array_unique($dirs) as $dir) {
            foreach (glob($dir . '/*.bak') ?: [] as $backup) {
                $output->writeln("  <error>Leftover backup:</error> <comment>./" . $pathUtil->relative($backup) . "</comment>");
                $advice[$this->backupAdvice(basename($backup), $dir === $root)] = true;
            }
        }

        if (empty($advice)) {
            $output->writeln("  No leftover backups found.");
            return;
        }
        foreach (array_keys($advice) as $line) {
            $output->writeln("  " . $line);
        }
    }

    private function backupAdvice(string $name, bool $isRoot): string
    {
        if (str_ends_with($name, '.install.bak')) {
            return "<comment>*.install.bak</comment>: left by an older plugin version, remove it.";
        }
        // uni:install moves vendor and composer.lock of packages, it restores them on the next run
        if (!$isRoot && in_array($name, ['vendor.bak', 'composer.lock.bak'], true)) {
            return "<comment>vendor.bak</comment>, <comment>composer.lock.bak</comment> of a package:"
                . " run <comment>uni:install</comment> without arguments to restore or reinstall the packages.";
        }

        // copies of the files uni:update and uni:version change
        return "<comment>composer.json.bak</comment>, monorepo <comment>composer.lock.bak</comment>:"
            . " uni:update or uni:version was interrupted. Compare each with the current file,"
            . " then restore it (<comment>mv file.bak file</comment>) or remove it.";
    }
}
