<?php

namespace SteadyUa\Unicorn;

use Composer\Composer;
use Composer\DependencyResolver\Request;
use Composer\Factory;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterFactory;
use Composer\Installer;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Locker;
use Composer\Package\PackageInterface;
use Composer\Package\Version\VersionParser;
use Composer\Policy\PolicyConfig;
use Composer\Repository\CompositeRepository;
use Composer\Repository\InstalledRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\RepositoryManager;
use Composer\Package\Link;
use Composer\Semver\Constraint\Constraint;
use Composer\Util\Platform;
use Symfony\Component\Console\Output\OutputInterface;

class Provider
{
    private array $config = [];
    private PathUtil $pathUtil;
    private ?Composer $uniComposer;
    /** @var array<string, string> local package name => version */
    private array $localRequires = [];
    private Composer $composer;
    /** repository manager of the current composer.json, before the monorepo root adoption */
    private RepositoryManager $repositoryManager;
    /** @var Link[]|null requires of the root composer.json, before the adoption */
    private ?array $rootRequires = null;
    private ?string $rootError = null;
    private bool $rootPrepared = false;

    /** Commands in the monorepo root that must not refresh the monorepo lock beforehand */
    private const ROOT_NO_REFRESH = [
        // resolve dependencies themselves
        'update', 'require', 'remove',
        // do not depend on the lock
        'run-script', 'exec', 'config', 'about',
        'uni:version', 'uni:update', 'uni:doctor',
    ];
    /** Commands allowed in the monorepo root even when the monorepo model failed to load */
    private const ROOT_SAFE = ['run-script', 'exec', 'config', 'about', 'uni:doctor'];

    public function __construct(string $cwd, Composer $composer)
    {
        $this->composer = $composer;
        $this->repositoryManager = $composer->getRepositoryManager();
        $this->pathUtil = new PathUtil($cwd);
        $unicornJsonFile = $this->findUnicornJsonFile($cwd);
        if ($unicornJsonFile) {
            $this->config = (new JsonFile($unicornJsonFile))->read();
            $this->config['path'] = $unicornJsonFile;
        }
    }

    private function findUnicornJsonFile(string $cwd): ?string
    {
        $path = Platform::getEnv('UNI_PATH');
        if ($path && file_exists($path)) {
            return $path;
        }
        $path = $cwd;
        $home = realpath(getenv('HOME') ?: getenv('USERPROFILE') ?: '/');
        while (dirname($path) !== $path && $path != $home) {
            $unicornJsonFile = $path . '/composer.json';
            if (file_exists($unicornJsonFile)) {
                $config = (new JsonFile($unicornJsonFile))->read();
                if (isset($config['type']) && $config['type'] === 'monorepo') {
                    return $unicornJsonFile;
                }
            }
            $path = dirname($path);
        }

        return null;
    }

    public function getDir(): string
    {
        return dirname($this->config['path']);
    }

    private function getInstalledInfo(): ?array
    {
        $path = $this->getDir() . '/vendor/composer/installed.php';
        if (file_exists($path)) {
            $installedInfo = include $path;
            return $installedInfo['versions'];
        }

        return null;
    }

    private function injectUniRepo()
    {
        if (empty($this->config)) {
            return;
        }

        $uniRepoCfg = [
            'type' => 'path',
            'url' => $this->relative($this->getDir() . '/vendor/*/*'),
            'options' => ['versions' => []],
        ];
        foreach ($this->getInstalledInfo() ?? [] as $packageName => $info) {
            if (isset($info['pretty_version'])) {
                $uniRepoCfg['options']['versions'][$packageName] = $info['pretty_version'];
            }
        }
        if (Platform::getEnv('UNI_BUILD')) {
            $uniRepoCfg['options']['symlink'] = false;
        }

        $rm = $this->composer->getRepositoryManager();
        $rm->setRepositoryClass('path', LocalPathRepository::class);
        $rm->prependRepository(
            $rm->createRepository($uniRepoCfg['type'], $uniRepoCfg)
        );
    }

    private function changeDir(string $dir): string
    {
        $cwd = getcwd();
        $this->pathUtil = new PathUtil($dir);
        chdir($dir);

        return $cwd;
    }

    public function setupUniComposer(IOInterface $io): void
    {
        $currentPackageName = $this->composer->getPackage()->getName();
        $isRoot = $currentPackageName == '__root__' || $this->isMonorepoRoot();
        if (!$isRoot && !$this->localRepo()->findPackage($currentPackageName, '*')) {
            return;
        }

        if (!$isRoot) {
            $this->applyRootPolicy();
        }

        if (!isset($_SERVER['backup_composer']) && file_exists('composer.json')) {
            $_SERVER['backup_composer'] = file_get_contents('composer.json');
        }

        $this->uniComposer = null;
        $cwd = $this->changeDir($uniDir = $this->getDir());
        if ($io->isVerbose()) {
            $io->write(" \xf0\x9f\xa6\x84 <info> initialization: $uniDir</info>");
        }
        $verbose = $io->isVerbose()
            ? OutputInterface::VERBOSITY_VERBOSE
            : ($io->isVeryVerbose() ? OutputInterface::VERBOSITY_VERY_VERBOSE : OutputInterface::VERBOSITY_NORMAL);
        $uniIo = new BufferIO('', $verbose);
        $uniComposer = $this->uniComposer($uniIo);

        $isLocked = $uniComposer->getLocker()->isLocked();
        $isFresh = $isLocked && $uniComposer->getLocker()->isFresh();
        $isHashFresh = $isFresh;
        $vendorExists = file_exists($uniComposer->getConfig()->get('vendor-dir'));

        if ($isLocked) {
            $lockedRepo = $uniComposer->getLocker()->getLockedRepository();
        }
        $localRepo = $this->localRepo();

        // check new not installed packages
        if ($isFresh) {
            $installedInfo = $this->getInstalledInfo();
            if (!isset($installedInfo)) {
                $isFresh = false;
            } else {
                foreach ($lockedRepo->getPackages() as $package) {
                    $installedPackage = $installedInfo[$package->getName()] ?? null;
                    if (
                        !isset($installedPackage)
                        || $installedPackage['version'] != $package->getVersion()
                    ) {
                        $isFresh = false;
                        break;
                    }
                }
            }
        }
        if ($io->isVeryVerbose()) {
            $io->write(sprintf(
                "isLocked: %d, isFresh: %d, vendorExists: %d",
                $isLocked,
                $isFresh,
                $vendorExists,
            ));
        }

        if (!$isLocked || !$isFresh || !$vendorExists) {

            // refresh
            $install = Installer::create($uniIo, $uniComposer);
            $install
                ->disablePlugins()
                ->setDevMode()
                ->setDumpAutoloader()
                ->setPlatformRequirementFilter(PlatformRequirementFilterFactory::ignoreNothing())
            ;

            // Composer commands do it themselves, but here the installer is used directly
            if ($this->isBlockingDisabled() && method_exists(Installer::class, 'setPolicyConfig')) {
                $install->setPolicyConfig(
                    PolicyConfig::fromConfig($uniComposer->getConfig())->withBlockingDisabled()
                );
            }

            if (!$isLocked) {
                $install->setUpdate(true);
            } elseif (!$isFresh || !$vendorExists) {
                $updateList = [];
                foreach ($localRepo->getPackages() as $package) {
                    $lockedPackage = $lockedRepo->findPackage($package->getName(), '*');
                    if (!isset($lockedPackage)
                        || $lockedPackage->getDistReference() !== $package->getDistReference()
                    ) {
                        $updateList[] = $package->getName();
                    }
                    foreach ($package->getRequires() as $reqName => $reqLink) {
                        if (str_contains($reqName, '/')) {
                            $lockedPackage = $lockedRepo->findPackage($reqName, '*');
                            if ($lockedPackage) {
                                $locked = new Constraint('=', $lockedPackage->getVersion());
                                if (!$reqLink->getConstraint()->matches($locked)) {
                                    $updateList[] = $reqName;
                                }
                            }
                        }
                    }
                    foreach ($package->getDevRequires() as $reqName => $reqLink) {
                        if (str_contains($reqName, '/')) {
                            $lockedPackage = $lockedRepo->findPackage($reqName, '*');
                            if ($lockedPackage) {
                                $locked = new Constraint('=', $lockedPackage->getVersion());
                                if (!$reqLink->getConstraint()->matches($locked)) {
                                    $updateList[] = $reqName;
                                }
                            }
                        }
                    }
                }
                $updateList = array_unique($updateList);

                // detect removed
                foreach ($lockedRepo->getPackages() as $package) {
                    if ($package->getDistType() != 'path') {
                        continue;
                    }
                    $lockedPackage = $localRepo->findPackage($package->getName(), '*');
                    if (!isset($lockedPackage)) {
                        $updateList[] = $package->getName();
                    }
                }

                // root require / require-dev / conflict
                $updateList = array_values(array_unique(array_merge(
                    $updateList,
                    $this->rootUpdateList($lockedRepo)
                )));

                // The lock hash is stale (e.g. a root constraint changed) but every locked version is
                // still acceptable: re-resolve only the local path packages, which keeps all other
                // versions and rewrites the lock with the current hash.
                if (!$updateList && !$isHashFresh) {
                    foreach ($localRepo->getPackages() as $package) {
                        $updateList[] = $package->getName();
                    }
                }

                if ($updateList) {
                    $install
                        ->setUpdate(true)
                        ->setUpdateAllowList($updateList)
                        ->setUpdateAllowTransitiveDependencies(Request::UPDATE_ONLY_LISTED)
                    ;
                }
            }

            if ($install->run()) {
                $io->writeError(" \xf0\x9f\xa6\x84 <error> Dependency error </error>");
                $io->writeError($uniIo->getOutput());
                $this->changeDir($cwd);
                if (isset($_SERVER['backup_composer'])
                    && file_get_contents('composer.json') !== $_SERVER['backup_composer']
                ) {
                    $io->writeError('<error> Reverting composer.json original content. </error>');
                    file_put_contents('composer.json', $_SERVER['backup_composer']);
                }
                exit(1);
            } elseif ($io->isVerbose()) {
                $output = array_filter(
                    preg_split("/[\n\r]+/", $uniIo->getOutput()),
                    function ($line) {
                        if (preg_match('/Dependency .+ root dependencies/', $line)
                            || preg_match('/Package .+ is abandoned/', $line)
                            || strpos($line, 'looking for funding')
                            || strpos($line, 'composer fund')
                        ) {
                            return false;
                        }
                        return true;
                    }
                );
                $io->writeError($output);
            }

        } elseif ($io->isVerbose()) {
            $io->write('    <info> Nothing to install, update or remove </info>');
        }

        $this->changeDir($cwd);

        if (!$isRoot) {
            $this->trustMonorepoLock();
            $dm = $this->composer->getDownloadManager();
            $dm->setDownloader('path', new LocalPathDownloader($dm->getDownloader('path'), $io));
            $this->injectUniRepo();
        }
    }

    /**
     * True when the current Composer instance was created from the monorepo root composer.json.
     */
    public function isMonorepoRoot(): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        $composerFile = realpath(Factory::getComposerFile());

        return $composerFile !== false && $composerFile === realpath($this->config['path']);
    }

    /**
     * Turns the root Composer instance into the monorepo model, so that native commands
     * (install, update, require, remove, show, why, audit...) operate on the monorepo lock.
     * Called on plugin activation; a failure is reported by beforeCommand().
     */
    public function adoptRootComposer(IOInterface $io): void
    {
        try {
            $this->doAdoptRootComposer($io);
            $this->rootError = null;
        } catch (\Throwable $e) {
            $this->rootError = $e->getMessage();
        }
    }

    private function doAdoptRootComposer(IOInterface $io): void
    {
        // rebuild from the current files (the lock may have been refreshed in between)
        $this->uniComposer = null;
        $uniComposer = $this->uniComposer($io);
        $rootPackage = $this->composer->getPackage();
        $this->rootRequires ??= $rootPackage->getRequires();

        // local packages + root's own requires (root wins on the same name)
        $requires = (new ArrayLoader())->parseLinks(
            $rootPackage->getName(),
            $rootPackage->getPrettyVersion(),
            'requires',
            $this->localRequires
        );
        foreach ($this->rootRequires as $name => $link) {
            $requires[$name] = $link;
        }
        $rootPackage->setRequires($requires);

        $this->composer->setRepositoryManager($uniComposer->getRepositoryManager());
        $this->composer->setLocker($uniComposer->getLocker());
        $dm = $this->composer->getDownloadManager();
        $pathDownloader = $dm->getDownloader('path');
        if (!$pathDownloader instanceof LocalPathDownloader) {
            $dm->setDownloader('path', new LocalPathDownloader($pathDownloader, $io));
        }
    }

    /**
     * Runs once before a command in the monorepo root (from PRE_COMMAND_RUN or the uni command itself):
     * refreshes the monorepo lock with the local package changes, unless the command resolves
     * dependencies itself or does not need the lock.
     */
    public function beforeCommand(string $command, IOInterface $io): void
    {
        if ($this->rootPrepared || !$this->isMonorepoRoot()) {
            return;
        }
        $this->rootPrepared = true;

        if (isset($this->rootError)) {
            if (in_array($command, self::ROOT_SAFE, true)) {
                return;
            }
            $io->writeError(" \xf0\x9f\xa6\x84 <error> Initialization error </error>");
            $io->writeError('<error>' . $this->rootError . '</error>');
            exit(1);
        }

        if (in_array($command, self::ROOT_NO_REFRESH, true)) {
            return;
        }

        try {
            $this->setupUniComposer($io); // exits on a dependency error
            $this->doAdoptRootComposer($io);
        } catch (\Throwable $e) {
            $io->writeError(" \xf0\x9f\xa6\x84 <error> Initialization error </error>");
            $io->writeError('<error>' . $e->getMessage() . '</error>');
            exit(1);
        }
    }

    public function uniComposer(?IOInterface $io = null): Composer
    {
        if (isset($this->uniComposer)) {
            return $this->uniComposer;
        }

        $io = $io ?? new NullIO();

        $unicornDir = $this->getDir();
        $uniConfig = [
            'name' => 'local/unicorn',
            'version' => '1.0.0',
            'type' => 'metapackage',
            'require' => [],
            'config' => [
                'vendor-dir' => $unicornDir . '/vendor',
            ] + $this->rootPolicy(),
        ];
        if ($this->isBlockingDisabled() && !method_exists(Installer::class, 'setPolicyConfig')) {
            // Composer 2.9
            $uniConfig['config']['audit']['block-insecure'] = false;
            $uniConfig['config']['audit']['block-abandoned'] = false;
        }

        if (isset($this->config['minimum-stability'])) {
            $uniConfig['minimum-stability'] = $this->config['minimum-stability'];
        }
        if (isset($this->config['prefer-stable'])) {
            $uniConfig['prefer-stable'] = $this->config['prefer-stable'];
        }
        // root require / require-dev / conflict apply to the whole monorepo
        // (passed through the config so that stability flags like "@dev" are honoured)
        $rootLinks = $this->rootLinks();
        $uniConfig = $rootLinks + $uniConfig;
        $composer = (new Factory())->createComposer($io, $uniConfig, true, $unicornDir);

        // init repos
        $rm = $composer->getRepositoryManager();
        $rm->setRepositoryClass('path', UniLocalPathRepository::class);
        $requires = [];
        $references = [];
        foreach ($this->reposFromFile($this->config) as $cfg) {
            $rm->addRepository(
                $repo = $rm->createRepository($cfg['type'], $cfg)
            );
            if ($cfg['type'] == 'path') {
                foreach ($repo->getPackages() as $package) {
                    if (isset($package->getExtra()['uni_exclude'])) {
                        continue;
                    }
                    $requires[$package->getName()] = $package->getVersion();
                    $references[$package->getName()] = $package->getDistReference();
                }
            }
        }

        // init locker
        $lockFile = new JsonFile($unicornDir . '/composer.lock', null, $io);
        // Lock content hash: local package references + root links.
        // Root links are added only when present, so existing locks keep their hash.
        $lockContent = ['extra' => ['options' => $references]] + $rootLinks;
        $locker = new Locker(
            $io,
            $lockFile,
            $composer->getInstallationManager(),
            json_encode($lockContent, JSON_UNESCAPED_SLASHES),
            $composer->getLoop()->getProcessExecutor()
        );
        $composer->setLocker($locker);
        $dm = $composer->getDownloadManager();
        $dm->setDownloader('path', new LocalPathDownloader($dm->getDownloader('path'), $io));

        // inject requires
        $uniPackage = $composer->getPackage();
        $links = (new ArrayLoader())->parseLinks(
            $uniPackage->getName(),
            $uniPackage->getPrettyVersion(),
            'requires',
            $requires
        );
        // root requires win over the local package of the same name
        $uniPackage->setRequires(array_merge($links, $uniPackage->getRequires()));
        $this->localRequires = $requires;

        return $this->uniComposer = $composer;
    }

    /**
     * Dependency policy sections of the monorepo root composer.json:
     * "policy" (Composer 2.10+) and its predecessor "audit".
     *
     * @return array<string, mixed>
     */
    private function rootPolicy(): array
    {
        return array_intersect_key($this->config['config'] ?? [], ['policy' => true, 'audit' => true]);
    }

    /**
     * Makes the current package use the dependency policy of the monorepo root.
     */
    public function applyRootPolicy(): void
    {
        $rootPolicy = $this->rootPolicy();
        $config = $this->composer->getConfig();
        if (isset($rootPolicy['audit'])) {
            $config->merge(['config' => ['audit' => $rootPolicy['audit']]], $this->config['path']);
        }
        if (isset($rootPolicy['policy'])) {
            // Config::merge() would combine it with the policy of the package. The root replaces it:
            // only the global config (COMPOSER_HOME) stays underneath.
            $effective = Factory::createConfig();
            $effective->merge(['config' => ['policy' => $rootPolicy['policy']]], $this->config['path']);
            $config->merge(['config' => ['policy' => false]]);
            $config->merge(
                ['config' => ['policy' => $effective->raw()['config']['policy']]],
                $this->config['path']
            );
        }
    }

    /**
     * Turns off blocking by advisories (and abandoned packages) for the current local package.
     * Its versions are already selected by the monorepo lock, and Composer does not block
     * an install from a lock either. New versions are checked when the monorepo lock is resolved.
     * Other policies and the audit report are not affected.
     */
    public function trustMonorepoLock(): void
    {
        $config = $this->composer->getConfig();
        $policy = $config->raw()['config']['policy'] ?? null;
        if ($policy === null) {
            // Composer 2.9, older versions ignore it
            $config->merge(['config' => ['audit' => ['block-insecure' => false]]]);
        } elseif ($policy !== false && ($policy['advisories'] ?? null) !== false) {
            $config->merge(['config' => ['policy' => ['advisories' => ['block' => false]]]]);
        }
    }

    private function isBlockingDisabled(): bool
    {
        foreach (['COMPOSER_NO_BLOCKING', 'COMPOSER_NO_SECURITY_BLOCKING'] as $name) {
            if (filter_var(Platform::getEnv($name), FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Non-empty require / require-dev / conflict sections of the monorepo root composer.json.
     *
     * @return array<string, array<string, string>>
     */
    private function rootLinks(): array
    {
        $links = [];
        foreach (['require', 'require-dev', 'conflict'] as $key) {
            if (!empty($this->config[$key]) && is_array($this->config[$key])) {
                $links[$key] = $this->config[$key];
            }
        }

        return $links;
    }

    /**
     * Packages that must be updated in the monorepo lock because of the root links:
     * required but missing or not matching the locked version, or the locked version is in conflict.
     *
     * @return string[]
     */
    private function rootUpdateList(RepositoryInterface $lockedRepo): array
    {
        $parser = new VersionParser();
        $rootLinks = $this->rootLinks();
        $updateList = [];

        $requires = array_merge($rootLinks['require'] ?? [], $rootLinks['require-dev'] ?? []);
        foreach ($requires as $name => $constraint) {
            if (!str_contains($name, '/')) {
                continue;
            }
            $lockedPackage = $lockedRepo->findPackage($name, '*');
            if (!$lockedPackage
                || !$parser->parseConstraints($constraint)->matches(
                    new Constraint('=', $lockedPackage->getVersion())
                )
            ) {
                $updateList[] = $name;
            }
        }

        foreach ($rootLinks['conflict'] ?? [] as $name => $constraint) {
            $lockedPackage = $lockedRepo->findPackage($name, '*');
            if ($lockedPackage
                && $parser->parseConstraints($constraint)->matches(
                    new Constraint('=', $lockedPackage->getVersion())
                )
            ) {
                $updateList[] = $name;
            }
        }

        return $updateList;
    }

    public function localRepo(): CompositeRepository
    {
        $rm = $this->repositoryManager;
        $repo = new CompositeRepository([]);

        foreach ($this->reposFromFile($this->config) as $cfg) {
            if ($cfg['type'] == 'path') {
                $pathRepo = $rm->createRepository($cfg['type'], $cfg);
                foreach ($pathRepo->getPackages() as $package) {
                    if (isset($package->getExtra()['uni_exclude'])) {
                        $pathRepo->removePackage($package);
                    }
                }
                $repo->addRepository($pathRepo);
            }
        }

        return $repo;
    }

    private function reposFromFile(array $pkgInfo): array
    {
        if (!isset($pkgInfo['repositories'])) {
            return [];
        }
        $repoList = [];
        $dirPath = $dirPath ?? dirname($pkgInfo['path']);
        $pathUtil = new PathUtil($dirPath);
        foreach ($pkgInfo['repositories'] as $repo) {
            $repo['options']['reference'] = 'config';
            if ($repo['type'] == 'path' && PathUtil::isRelative($repo['url'])) {
                $repo['url'] = $this->relative($pathUtil->absolute($repo['url']));
            }
            $repoList[] = $repo;
        }

        return array_reverse($repoList);
    }

    public function relative(string $url, bool $fromRoot = false): string
    {
        if ($fromRoot) {
            $url = realpath($this->getDir() . '/' . $url);
        }
        $path = $url;
        $pos = strpos($url, '/*');
        if ($pos) {
            $path = substr($url, 0, $pos);
        }
        $path = $this->pathUtil->relative($path);
        if (substr($path, 0, 1) !== '.') {
            $path = './' . $path;
        }
        if ($pos) {
            $path .= substr($url, $pos);
        }

        return $path;
    }

    public function isActive(): bool
    {
        return !empty($this->config);
    }

    public function getBuildInstallOptions(): string
    {
        return $this->config['extra']['build-install-options'] ?? '';
    }

    public function getMinimumStability(): string
    {
        return $this->config['minimum-stability'] ?? 'stable';
    }

    public function getPostUpdateScripts(): array
    {
        $scripts = $this->config['extra']['post-update-scripts'] ?? [];
        if (is_string($scripts)) {
            return [$scripts];
        }

        return $scripts;
    }

    public function getSplitConfig(): array
    {
        return $this->config['extra']['uni-split'] ?? [];
    }

    public function composer(): Composer
    {
        return $this->composer;
    }

    private function processDepsResults(array $results): array
    {
        $depends = [];
        while (!empty($results)) {
            $queue = [];
            foreach ($results as $result) {
                [$depPkg, , $children] = $result;
                if (!isset($depends[$depPkg->getName()])) {
                    $depends[$depPkg->getName()] = $this->localRepo()->findPackage($depPkg->getName(), '*');
                }
                if ($children) {
                    $queue = array_merge($queue, $children);
                }
            }
            $results = $queue;
        }

        return $depends;
    }

    /**
     * @param PackageInterface $package
     * @param string $constraint
     * @param bool $recursive
     * @return array<string, PackageInterface>
     */
    public function getProhibits(PackageInterface $package, string $constraint, bool $recursive = false): array
    {
        $installedRepo = new InstalledRepository(
            [$this->uniComposer()->getRepositoryManager()->getLocalRepository()]
        );
        $needle = $package->getName();
        $results = $installedRepo->getDependents(
            [$needle],
            (new VersionParser())->parseConstraints($constraint),
            true,
            $recursive
        );

        return $this->processDepsResults($results);
    }

    /**
     * @param PackageInterface $package
     * @param bool $recursive
     * @return array<string, PackageInterface>
     */
    public function getDepends(PackageInterface $package, bool $recursive = false): array
    {
        $installedRepo = new InstalledRepository(
            [$this->uniComposer()->getRepositoryManager()->getLocalRepository()]
        );
        $needle = $package->getName();
        $results = $installedRepo->getDependents(
            [$needle],
            null,
            false,
            $recursive
        );

        return $this->processDepsResults($results);
    }

    public function unicornJsonFile(): ?string
    {
        return $this->config['path'] ?? null;
    }
}
