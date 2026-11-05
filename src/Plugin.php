<?php

namespace SteadyUa\Unicorn;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use SteadyUa\Unicorn\Command\BuildCommand;
use SteadyUa\Unicorn\Command\InstallCommand;
use SteadyUa\Unicorn\Command\WhyNotCommand;
use SteadyUa\Unicorn\Command\UpdateCommand;
use SteadyUa\Unicorn\Command\RunCommand;
use SteadyUa\Unicorn\Command\ShowCommand;
use SteadyUa\Unicorn\Command\NamespaceCommand;
use SteadyUa\Unicorn\Command\WhyCommand;
use SteadyUa\Unicorn\Command\ServerCommand;
use SteadyUa\Unicorn\Command\VersionCommand;
use SteadyUa\Unicorn\Command\DoctorCommand;
use SteadyUa\Unicorn\Command\SplitCommand;

class Plugin implements PluginInterface, Capable, CommandProvider
{
    private static Provider $provider;

    public function activate(Composer $composer, IOInterface $io)
    {
        self::$provider = new Provider(getcwd(), $composer);
        if (!self::$provider->isActive()) {
            return;
        }

        $task = $GLOBALS['argv'][1] ?? 'help';

        // PROTOTYPE: native composer commands in the monorepo root run against the monorepo model
        if (self::$provider->isMonorepoRoot() && !str_starts_with($task, 'uni:')) {
            try {
                self::$provider->adoptRootComposer($io);
            } catch (\Throwable $e) {
                $io->writeError(" \xf0\x9f\xa6\x84 <error> Initialization error </error>");
                $io->writeError('<error>' . $e->getMessage() . '</error>');
                exit(1);
            }
            return;
        }

        if (in_array(
            $task,
            ['help', 'run', 'run-script', 'exec', 'config', 'about', 'uni:version', 'uni:update', 'uni:doctor']
        )) {
            return;
        }

        try {
            self::$provider->setupUniComposer($io);
        } catch (\Throwable $e) {
            $io->writeError(" \xf0\x9f\xa6\x84 <error> Initialization error </error>");
            $io->writeError('<error>' . $e->getMessage() . '</error>');
        }
    }

    public function getCommands(): array
    {
        $commands = [
            new DoctorCommand(self::$provider),
        ];

        if (!self::$provider->isActive()) {
            return $commands;
        }

        return array_merge($commands, [
            new WhyCommand(self::$provider),
            new WhyNotCommand(self::$provider),
            new ShowCommand(self::$provider),
            new NamespaceCommand(self::$provider),
            new InstallCommand(self::$provider),
            new VersionCommand(self::$provider),
            new RunCommand(self::$provider),
            new UpdateCommand(self::$provider),
            new ServerCommand(self::$provider),
            new BuildCommand(self::$provider),
            new SplitCommand(self::$provider),
        ]);
    }

    public function getCapabilities(): array
    {
        return [
            CommandProvider::class => self::class
        ];
    }

    public function deactivate(Composer $composer, IOInterface $io)
    {
    }

    public function uninstall(Composer $composer, IOInterface $io)
    {
    }
}
