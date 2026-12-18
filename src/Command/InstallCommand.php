<?php

namespace SteadyUa\Unicorn\Command;

use Composer\Command\BaseCommand;
use SteadyUa\Unicorn\Action\AbstractAction;
use SteadyUa\Unicorn\Action\BackupAction;
use SteadyUa\Unicorn\Action\InstallAction;
use SteadyUa\Unicorn\Action\InstalledHookAction;
use SteadyUa\Unicorn\Provider;
use SteadyUa\Unicorn\Utils;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class InstallCommand extends BaseCommand
{
    private Provider $provider;

    public function __construct(Provider $provider)
    {
        $this->provider = $provider;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('uni:install')
            ->setAliases(['uni:i'])
            ->setDescription('Install monorepo packages.')
            ->setDefinition([
                new InputArgument(
                    'packages',
                    InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                    'Optional package name'
                ),
            ])
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $localRepo = $this->provider->localRepo();
        $packagesArg = $input->getArgument('packages');
        $packages = [];
        if (!empty($packagesArg)) {
            foreach ($packagesArg as $packageName) {
                if ($packageName == 'self') {
                    $packageName = $this->provider->composer()->getPackage()->getName();
                    if ($packageName == '__root__') {
                        $output->writeln('Could not find a composer.json file in ' . getcwd());
                        return self::FAILURE;
                    }
                }
                $package = $localRepo->findPackage($packageName, '*');
                if (!isset($package)) {
                    $output->writeln('<error>Not found: ' . $packageName . '</error>');
                    continue;
                }
                $packages[] = $package;
            }
        } else {
            $packages = $localRepo->getPackages();
        }
        if (count($packages) == 0) {
            return self::SUCCESS;
        }

        $output->writeln('<info>Packages: ' . count($packages) . '</info>');
        if ($output->isVerbose()) {
            foreach ($packages as $package) {
                $output->writeln($package->getName() . "\t" . $package->getDistUrl());
            }
        }

        $io = $this->getIO();
        $utils = new Utils($io, $output);

        // a failure of any package rolls back all of them
        $hookCmd = new InstalledHookAction($utils, $packages);
        $cmd = AbstractAction::emptyCmd();
        $cmd->setNext($hookCmd)
            ->setNext((new BackupAction())->addInstall($packages))
            ->setNext(new InstallAction($utils, $packages));

        $res = AbstractAction::runLocked($cmd, $io, $this->provider->getDir());

        return $res || $hookCmd->isFailed() ? self::FAILURE : self::SUCCESS;
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->provider->beforeCommand($this->getName(), $this->getIO());
    }
}
