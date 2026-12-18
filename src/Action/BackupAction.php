<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;
use Throwable;

/**
 * The first step of a chain: backs up the files the next steps change.
 * They are restored if a later step fails, and deleted if the whole chain succeeds.
 */
class BackupAction extends AbstractAction
{
    private FileBackup $backup;

    public function __construct()
    {
        $this->backup = new FileBackup();
    }

    /**
     * Files copied to backup, e.g. the monorepo composer.lock.
     */
    public function addFiles(string ...$files): self
    {
        foreach ($files as $file) {
            $this->backup->addFile($file);
        }

        return $this;
    }

    /**
     * composer.json of the packages, copied to backup.
     *
     * @param PackageInterface[] $packages
     */
    public function addPackageFiles(array $packages): self
    {
        foreach ($packages as $package) {
            $this->backup->addFile($this->packageFile($package));
        }

        return $this;
    }

    /**
     * vendor and composer.lock of the packages to be reinstalled, moved to backup.
     *
     * @param PackageInterface[] $packages
     */
    public function addInstall(array $packages): self
    {
        foreach ($packages as $package) {
            $this->backup->addMove($this->packageVendorDir($package), $this->packageLockFile($package));
        }

        return $this;
    }

    public function exec(IOInterface $io): void
    {
        $this->backup->backup();
        parent::exec($io);
        try {
            $this->backup->clean();
        } catch (Throwable $e) {
            // the changes are done, a partly removed backup could not be restored anyway
            $io->writeError('<warning>The backup is not removed: ' . $e->getMessage() . '</warning>');
            $io->writeError('<warning>Run uni:doctor to find what is left.</warning>');
        }
    }

    public function undo(IOInterface $io): void
    {
        $this->backup->restore();
        parent::undo($io);
    }
}
