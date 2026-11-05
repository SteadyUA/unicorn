<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use RuntimeException;

class ReqTryInstallAction extends AbstractAction
{
    private array $packageName;
    private ?string $monorepoDir;

    /**
     * @param string[] $packageName local packages to install
     * @param string|null $monorepoDir without local packages, only the monorepo itself is installed there
     */
    public function __construct(array $packageName, ?string $monorepoDir = null)
    {
        $this->packageName = $packageName;
        $this->monorepoDir = $monorepoDir;
    }

    public function exec(IOInterface $io): void
    {
        if (empty($this->packageName) && isset($this->monorepoDir)) {
            // refreshes the monorepo lock without reinstalling every local package
            $this->run($io, 'composer install', 'composer install -n -d ' . escapeshellarg($this->monorepoDir));
        } else {
            $this->run($io, 'composer uni:install', 'composer uni:install -v ' . implode(' ', $this->packageName));
        }

        parent::exec($io);
    }

    public function undo(IOInterface $io): void
    {
        if (empty($this->packageName) && isset($this->monorepoDir)) {
            $this->run($io, 'undo composer install', 'composer install -n -d ' . escapeshellarg($this->monorepoDir));
        } else {
            $this->run($io, 'undo composer uni:install', 'composer uni:install');
        }

        parent::undo($io);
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
