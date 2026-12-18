<?php

namespace SteadyUa\Unicorn\Command;

use Composer\Command\BaseCommand;
use Composer\Json\JsonFile;
use Composer\Package\PackageInterface;
use Composer\Package\Version\VersionParser;
use SteadyUa\Unicorn\Action\AbstractAction;
use SteadyUa\Unicorn\Action\BackupAction;
use SteadyUa\Unicorn\Action\InstallAction;
use SteadyUa\Unicorn\Action\InstalledHookAction;
use SteadyUa\Unicorn\Action\ReqTryInstallAction;
use SteadyUa\Unicorn\Action\ReqUpdateFilesAction;
use SteadyUa\Unicorn\Action\RootUpdateFileAction;
use SteadyUa\Unicorn\Action\RunScriptsAction;
use SteadyUa\Unicorn\Provider;
use SteadyUa\Unicorn\Utils;
use SteadyUa\Unicorn\Version;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use UnexpectedValueException;

class UpdateCommand extends BaseCommand
{
    private const ROOT_SECTIONS = ['require', 'require-dev', 'conflict'];

    private Provider $provider;

    public function __construct(Provider $provider)
    {
        $this->provider = $provider;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('uni:update')
            ->setDescription('Update required packages in all dependents.')
            ->setDefinition(
                [
                    new InputArgument(
                        'packages',
                        InputArgument::IS_ARRAY | InputArgument::REQUIRED,
                        'Package name can also also include a version constraint,'
                        . ' e.g. foo/bar or foo/bar:1.0.0 or foo/bar=1.0.0 or "foo/bar 1.0.0".'
                    ),
                    new InputOption(
                        'root',
                        null,
                        InputOption::VALUE_NONE,
                        'Also write the constraint to "require" of the monorepo root composer.json, without asking.'
                    ),
                    new InputOption(
                        'conflict',
                        null,
                        InputOption::VALUE_NONE,
                        'Write to "conflict" of the monorepo root composer.json instead: versions below'
                        . ' the constraint are forbidden, e.g. ^7.4.23 -> <7.4.23. The package does not become'
                        . ' a dependency.'
                    ),
                ]
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getIO();

        // null: not requested; '': keep an existing root section or "require"
        $rootOption = null;
        if ($input->getOption('conflict')) {
            $rootOption = 'conflict';
        } elseif ($input->getOption('root')) {
            $rootOption = '';
        }

        $requirements = $this->normalizeRequirements($input->getArgument('packages'));

        $composer = $this->provider->uniComposer($io);
        $lockedRepository = $composer->getLocker()->getLockedRepository();
        $rootFile = $this->provider->unicornJsonFile();
        $rootJson = (new JsonFile($rootFile))->read();

        $changes = [];
        $rootChanges = [];
        $install = [];
        $localPackages = [];
        $localRepo = $this->provider->localRepo();
        foreach ($requirements as $package) {
            $name = $package['name'];
            if ($name == 'self') {
                $name = $this->provider->composer()->getPackage()->getName();
                if ($name == '__root__') {
                    $output->writeln('Could not find a composer.json file in ' . getcwd());
                    return self::FAILURE;
                }
            }

            $lockedPkg = $lockedRepository->findPackage($name, '*');
            $depends = [];
            if (isset($lockedPkg)) {
                if ($lockedPkg->getDistType() == 'path') {
                    $localPackages[$name] = $localRepo->findPackage($name, '*');
                }
                $depends = array_filter($this->provider->getDepends($lockedPkg));
            }

            if (isset($package['version'])) {
                $constraint = $package['version'];
            } elseif (isset($lockedPkg)) {
                $constraint = (new Version($lockedPkg->getVersion()))->minorConstraint();
            } else {
                $io->writeError('<error>' . $name . ' is not installed, specify a version constraint.</error>');
                return self::FAILURE;
            }
            try {
                (new VersionParser())->parseConstraints($constraint);
            } catch (UnexpectedValueException $e) {
                $io->writeError('<error>' . $e->getMessage() . '</error>');
                return self::FAILURE;
            }

            // monorepo root: an existing entry is always updated, a new one only on request
            $rootSection = $this->findRootSection($rootJson, $name);
            if (isset($rootOption)) {
                $rootSection = $rootOption ?: $rootSection ?? 'require';
            } elseif (!isset($rootSection) && empty($depends)) {
                $rootSection = $this->askRootSection($name);
                if (!isset($rootSection)) {
                    $io->writeError('No dependencies found: ' . $name);
                    return self::FAILURE;
                }
            }
            if (isset($rootSection)) {
                $rootConstraint = $constraint;
                if ($rootSection == 'conflict') {
                    $rootConstraint = $this->conflictConstraint($constraint);
                    if (!isset($rootConstraint)) {
                        $io->writeError(
                            '<error>' . $name . ':' . $constraint . ' has no lower bound to turn into a conflict.</error>'
                        );
                        return self::FAILURE;
                    }
                }
                $rootChanges[$name] = ['section' => $rootSection, 'constraint' => $rootConstraint];
                // local packages using it (also transitively) get the new version on reinstall
                if (isset($lockedPkg)) {
                    $install += $this->localPackages($this->provider->getDepends($lockedPkg, true));
                }
            }

            foreach ($depends as $depend) {
                if (!isset($changes[$depend->getName()])) {
                    $changes[$depend->getName()] = [
                        'pkg' => $depend,
                        'req' => [],
                    ];
                    $install[$depend->getName()] = $depend;
                    $install += $this->localPackages($this->provider->getDepends($depend, true));
                }
                $changes[$depend->getName()]['req'][$name] = $constraint;
            }
        }

        // updated local packages are reinstalled along with their dependents
        $install += $this->localPackages($localPackages);

        $utils = new Utils($io, $output);
        $backupCmd = (new BackupAction())
            ->addFiles($this->provider->getDir() . '/composer.lock', ...($rootChanges ? [$rootFile] : []))
            ->addPackageFiles(array_column($changes, 'pkg'))
            ->addInstall($install);
        $updateCmd = new ReqUpdateFilesAction($changes);
        $rootUpdateCmd = new RootUpdateFileAction($rootFile, $rootChanges);
        $tryInstallCmd = new ReqTryInstallAction($this->provider->getDir());
        $installCmd = new InstallAction($utils, $install);
        $hookCmd = new InstalledHookAction($utils, $install);

        $scripts = $this->provider->getPostUpdateScripts();
        if ($scripts) {
            $installCmd->setNext(new RunScriptsAction($utils, $scripts, $install));
        }

        $cmd = AbstractAction::emptyCmd();
        $cmd->setNext($hookCmd)
            ->setNext($backupCmd)
            ->setNext($updateCmd)
            ->setNext($rootUpdateCmd)
            ->setNext($tryInstallCmd)
            ->setNext($installCmd)
        ;

        $res = AbstractAction::runLocked($cmd, $io, $this->provider->getDir());

        return $res || $hookCmd->isFailed() ? self::FAILURE : self::SUCCESS;
    }

    private function findRootSection(array $rootJson, string $name): ?string
    {
        foreach (self::ROOT_SECTIONS as $section) {
            foreach (array_keys($rootJson[$section] ?? []) as $linkName) {
                if (strtolower($linkName) === strtolower($name)) {
                    return $section;
                }
            }
        }

        return null;
    }

    private function askRootSection(string $name): ?string
    {
        $io = $this->getIO();
        if (!$io->isInteractive()) {
            $io->writeError(
                "<warning>$name is not required by any local package."
                . ' Use --root or --conflict to add the constraint to the monorepo root composer.json.</warning>'
            );
            return null;
        }

        $choices = [
            'require' => 'add to "require" of the monorepo root composer.json',
            'conflict' => 'add as "conflict": forbid the versions below the constraint, not a dependency',
            'no' => 'cancel',
        ];
        $answer = $io->select(
            "<question>$name is not required by any local package. Add it to the monorepo root?</question>",
            $choices,
            'no'
        );

        return $answer === 'no' ? null : $answer;
    }

    /**
     * "^7.4.23" -> "<7.4.23", ">7.4" -> "<=7.4": versions below the constraint.
     */
    private function conflictConstraint(string $constraint): ?string
    {
        $lowerBound = (new VersionParser())->parseConstraints($constraint)->getLowerBound();
        if ($lowerBound->isZero()) {
            return null;
        }
        $version = preg_replace('{(\.0)+(-dev)?$}', '', $lowerBound->getVersion()) ?: '0';

        return ($lowerBound->isInclusive() ? '<' : '<=') . $version;
    }

    /**
     * @param array<string, PackageInterface|null> $packages
     * @return array<string, PackageInterface>
     */
    private function localPackages(array $packages): array
    {
        return array_filter($packages);
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->provider->beforeCommand($this->getName(), $this->getIO());
    }
}
