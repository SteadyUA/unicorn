<?php

namespace SteadyUa\Unicorn;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\IO\IOInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PreCommandRunEvent;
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

class Plugin implements PluginInterface, Capable, CommandProvider, EventSubscriberInterface
{
    private static Provider $provider;
    private static IOInterface $io;

    public function activate(Composer $composer, IOInterface $io)
    {
        self::$provider = new Provider(getcwd(), $composer);
        self::$io = $io;
        if (!self::$provider->isActive()) {
            return;
        }

        // Monorepo root: commands run against the monorepo model.
        // The lock refresh, which depends on the command, is done in Provider::beforeCommand().
        if (self::$provider->isMonorepoRoot()) {
            self::$provider->adoptRootComposer($io);
            return;
        }

        $task = $GLOBALS['argv'][1] ?? 'help';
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

    public static function getSubscribedEvents(): array
    {
        return [
            PluginEvents::PRE_COMMAND_RUN => 'onPreCommandRun',
        ];
    }

    public function onPreCommandRun(PreCommandRunEvent $event): void
    {
        if (isset(self::$provider) && self::$provider->isActive()) {
            self::$provider->beforeCommand($event->getCommand(), self::$io);
        }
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
