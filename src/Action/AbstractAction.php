<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;
use SteadyUa\Unicorn\MonorepoLock;
use Throwable;

abstract class AbstractAction
{
    protected ?AbstractAction $next = null;

    public function exec(IOInterface $io): void
    {
        if ($this->next) {
            $this->next->exec($io);
        }
    }

    public function undo(IOInterface $io): void
    {
        if ($this->next) {
            $this->next->undo($io);
        }
    }

    public static function emptyCmd(): AbstractAction
    {
        return new class extends AbstractAction {
        };
    }

    public static function runCmd(AbstractAction $cmd, IOInterface $io): int
    {
        try {
            $cmd->exec($io);
        } catch (Throwable $ex) {
            $io->write('<error> ' . $ex->getMessage() . ' </error> undo changes');
            try {
                $cmd->undo($io);
            } catch (Throwable $ex) {
                $io->write('<error> ' . $ex->getMessage() . ' </error> stopped');
            }

            return 1;
        }

        return 0;
    }

    /**
     * Runs the chain while no other command changes the monorepo, the undo included.
     */
    public static function runLocked(AbstractAction $cmd, IOInterface $io, string $monorepoDir): int
    {
        $lock = new MonorepoLock($monorepoDir);
        try {
            $acquired = $lock->acquire();
        } catch (Throwable $e) {
            $io->writeError('<error>' . $e->getMessage() . '</error>');
            return 1;
        }
        if (!$acquired) {
            $io->writeError('<error>Another unicorn command is changing this monorepo, wait until it finishes.</error>');
            return 1;
        }
        try {
            return self::runCmd($cmd, $io);
        } finally {
            $lock->release();
        }
    }

    public function setNext(AbstractAction $next): AbstractAction
    {
        $this->next = $next;

        return $next;
    }

    protected function packageFile(PackageInterface $package): string
    {
        return $package->getDistUrl()  . '/composer.json';
    }

    protected function packageLockFile(PackageInterface $package): string
    {
        return $package->getDistUrl()  . '/composer.lock';
    }

    protected function packageVendorDir(PackageInterface $package): string
    {
        return $package->getDistUrl()  . '/vendor';
    }
}
