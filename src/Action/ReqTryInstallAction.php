<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use RuntimeException;

class ReqTryInstallAction extends AbstractAction
{
    private string $monorepoDir;

    public function __construct(string $monorepoDir)
    {
        $this->monorepoDir = $monorepoDir;
    }

    /**
     * Refreshes the monorepo lock with the changed composer.json files, without reinstalling
     * local packages: they are installed by the next steps.
     */
    public function exec(IOInterface $io): void
    {
        $this->run($io, 'composer install', $this->monorepoInstallCommand());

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
