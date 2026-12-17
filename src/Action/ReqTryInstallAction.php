<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use RuntimeException;

class ReqTryInstallAction extends AbstractAction
{
    private array $packageName;
    private string $monorepoDir;

    /**
     * @param string[] $packageName local packages to install
     * @param string $monorepoDir without local packages, only the monorepo itself is installed there
     */
    public function __construct(array $packageName, string $monorepoDir)
    {
        $this->packageName = $packageName;
        $this->monorepoDir = $monorepoDir;
    }

    public function exec(IOInterface $io): void
    {
        if (empty($this->packageName)) {
            // refreshes the monorepo lock without reinstalling every local package
            $this->run($io, 'composer install', $this->monorepoInstallCommand());
        } else {
            $this->run($io, 'composer uni:install', 'composer uni:install -v ' . implode(' ', $this->packageName));
        }

        parent::exec($io);
    }

    public function undo(IOInterface $io): void
    {
        // Brings the monorepo vendor in line with the restored lock.
        // Local packages are not reinstalled, their vendor is restored from the backup.
        $this->run($io, 'undo composer install', $this->monorepoInstallCommand());

        parent::undo($io);
    }

    private function monorepoInstallCommand(): string
    {
        return 'composer install -n -d ' . escapeshellarg($this->monorepoDir);
    }

    private function run(IOInterface $io, string $title, string $command): void
    {
        $io->write('<info>' . $title . '</info>');
        exec($command . ' 2>&1', $output, $return);
        if ($return) {
            $io->write($output);
            throw new RuntimeException($title . ' failed');
        }
    }
}
