<?php

namespace SteadyUa\Unicorn;

use Composer\IO\IOInterface;
use Composer\Package\CompletePackageInterface;
use Composer\Package\PackageInterface;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use RuntimeException;
use SteadyUa\Unicorn\Action\FileBackup;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

class Utils
{
    private IOInterface $io;
    private OutputInterface $output;

    public function __construct(IOInterface $io, OutputInterface $output)
    {
        $this->io = $io;
        $this->output = $output;
    }

    /**
     * @param array $runScripts
     * @param array<string, CompletePackageInterface> $depends
     * @return int
     */
    public function runScripts(array $runScripts, array $depends): int
    {
        $promises = [];
        $process = new ProcessExecutor($this->io);
        $process->enableAsync();
        $errors = [];
        $tasks = [];
        foreach ($depends as $pkgName => $package) {
            $scripts = $package->getScripts();
            foreach ($runScripts as $name) {
                if (isset($scripts[$name])) {
                    if (!isset($tasks[$pkgName])) {
                        $tasks[$pkgName] = [];
                    }
                    $tasks[$pkgName][$name] = $name;
                }
            }
        }
        if (empty($tasks)) {
            $this->printReport($depends, $runScripts, $tasks);
            return 0;
        }

        $commands = [];
        foreach ($tasks as $pkgName => $scripts) {
            $package = $depends[$pkgName];
            $pkgDir = $package->getDistUrl();
            foreach ($scripts as $script) {
                $cmd = 'composer run ' . $script;
                $commands[] = [
                    'pkg' => $package->getName(),
                    'script' => $script,
                    'cmd' => $cmd,
                    'dir' => $pkgDir,
                ];
                $tasks[$package->getName()][$script] = '<info>Ok</info>';
            }
        }
        $errors = $this->exec($commands, false);
        foreach ($errors as $error) {
            $tasks[$error['pkg']][$error['script']] = '<error>Failed</error>';
        }

        $this->printReport($depends, $runScripts, $tasks);

        foreach ($errors as $error) {
            $this->io->write('<error> ' . $error['pkg'] . ' </error>');
            $this->io->write('<info> cmd: ' . $error['cmd'] . ' </info>');
            $this->io->write('<info> dir: ' . $error['dir'] . ' </info>');
            $this->io->write($error['out']);
        }

        return !empty($errors) ? 1 : 0;
    }

    /**
     * @param array{cmd:string,dir:string}[] $commands
     * @param callable(array): void|null $before called right before the command starts
     * @param callable(array, bool): void|null $after called with the result when the command is finished
     */
    private function exec(
        array $commands,
        bool $async = true,
        ?callable $before = null,
        ?callable $after = null
    ): array {
        $process = new ProcessExecutor($this->io);
        $errors = [];
        $start = function (array $command) use ($before): ?string {
            try {
                $before && $before($command);
            } catch (Throwable $e) {
                return $e->getMessage();
            }
            return null;
        };
        // $error is null on success
        $finish = function (array $command, ?string $error) use ($after, &$errors): void {
            try {
                $after && $after($command, $error === null);
            } catch (Throwable $e) {
                $error = trim($error . "\n" . $e->getMessage());
            }
            if ($error !== null) {
                $errors[] = $command + ['out' => $error];
            }
        };

        $progress = $this->io->getProgressBar();
        $progress->start(count($commands));
        if ($async) {
            $this->execAsync($commands, $process, $start, $finish, $progress);
        } else {
            foreach ($commands as $command) {
                $error = $start($command);
                if ($error === null) {
                    $output = '';
                    try {
                        $res = $process->execute($command['cmd'], $output, $command['dir']);
                        $error = $res === 0 ? null : $output . $process->getErrorOutput();
                    } catch (ProcessTimedOutException $e) {
                        $error = $output . $e->getMessage();
                    }
                }
                $finish($command, $error);
                $progress->advance();
            }
        }
        $progress->clear();

        return $errors;
    }

    /**
     * Commands are queued here and not in the executor, so that $start is called
     * right before the command is really started.
     */
    private function execAsync(
        array $commands,
        ProcessExecutor $process,
        callable $start,
        callable $finish,
        ProgressBar $progress
    ): void {
        $process->enableAsync();
        $maxJobs = (int) (Platform::getEnv('COMPOSER_MAX_PARALLEL_PROCESSES') ?: 10);
        $maxJobs = max(1, min(50, $maxJobs));
        $active = 0;
        $done = [];
        $timeouts = [];

        while ($commands || $active > 0) {
            while ($commands && $active < $maxJobs) {
                $command = array_shift($commands);
                $error = $start($command);
                if ($error !== null) {
                    $finish($command, $error);
                    $progress->advance();
                    continue;
                }
                $active++;
                $process->executeAsync($command['cmd'], $command['dir'])->then(
                    function (Process $job) use (&$done, &$timeouts, $command): void {
                        $error = $job->isSuccessful()
                            ? null
                            : $job->getOutput() . $job->getErrorOutput() . ($timeouts[spl_object_id($job)] ?? '');
                        $done[] = [$command, $error];
                    },
                    function (Throwable $e) use (&$done, $command): void {
                        $done[] = [$command, $e->getMessage()];
                    }
                );
            }

            try {
                $process->countActiveJobs(); // tick
            } catch (ProcessTimedOutException $e) {
                // the process is already stopped, the next tick reports it as failed
                $timeouts[spl_object_id($e->getProcess())] = $e->getMessage();
            }

            foreach ($done as [$command, $error]) {
                $active--;
                $finish($command, $error);
                $progress->advance();
            }
            $done = [];
            usleep(1000);
        }
    }

    /**
     * Reinstalls packages from scratch. The vendor and composer.lock of a package
     * that failed to install are restored.
     *
     * @param PackageInterface[] $packages
     */
    public function install(array $packages, string $options = '', bool $async = true): int
    {
        $commands = [];
        foreach ($packages as $package) {
            $commands[] = [
                'pkg' => $package,
                // exec: a timeout must stop composer itself, not only the shell
                'cmd' => trim('exec composer install -n ' . $options),
                'dir' => (string) realpath($package->getDistUrl()),
            ];
        }

        /** @var array<string, FileBackup> $backups */
        $backups = [];
        $errors = $this->exec(
            $commands,
            $async,
            function (array $command) use (&$backups): void {
                $dir = $command['dir'];
                if ($dir === '') {
                    throw new RuntimeException('Directory not found: ' . $command['pkg']->getDistUrl());
                }
                // uni:update and uni:version keep their own backup of the same paths
                $backups[$dir] = new FileBackup('.install.bak');
                $backups[$dir]->addMove($dir . '/vendor', $dir . '/composer.lock');
                $backups[$dir]->backup();
            },
            function (array $command, bool $isSuccessful) use (&$backups): void {
                $backup = $backups[$command['dir']] ?? null;
                if ($backup) {
                    $isSuccessful ? $backup->clean() : $backup->restore();
                }
            }
        );

        foreach ($errors as $error) {
            $this->io->write('<error> ' . $error['pkg']->getName() . ' </error>');
            $this->io->write('<info> cmd: ' . $error['cmd'] . ' </info>');
            $this->io->write('<info> dir: ' . $error['pkg']->getDistUrl() . ' </info>');
            $this->io->write($error['out']);
        }

        return !empty($errors) ? 1 : 0;
    }

    private function printReport(array $depends, array $runScripts, array $tasks): void
    {
        $rows = [];
        $headers = ["Package"];
        foreach ($runScripts as $script) {
            $headers[] = $script;
        }
        foreach ($depends as $pkgName => $package) {
            $row = [$pkgName];
            foreach ($runScripts as $script) {
                $row[] = $tasks[$pkgName][$script] ?? 'No';
            }
            $rows[] = $row;
        }

        $table = $this->table();
        $table->setHeaders($headers)->setRows($rows)->render();
    }

    public function table(): Table
    {
        $table = new Table($this->output);
        $table->setStyle('compact');
        $style = $table->getStyle();
        $style->setCellRowContentFormat('%s  ');

        return $table;
    }
}
