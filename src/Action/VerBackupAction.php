<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;

class VerBackupAction extends AbstractAction
{
    private FileBackup $backup;

    /**
     * @param PackageInterface $package
     * @param PackageInterface[] $blocked
     * @param PackageInterface[] $install packages whose vendor and composer.lock are moved to backup
     * @param string|null $monorepoLockFile monorepo composer.lock, copied to backup
     */
    public function __construct(
        PackageInterface $package,
        array $blocked,
        array $install,
        ?string $monorepoLockFile = null
    ) {
        $this->backup = new FileBackup();
        if ($monorepoLockFile !== null) {
            $this->backup->addFile($monorepoLockFile);
        }
        $this->backup->addFile($this->packageFile($package));
        foreach ($blocked as $blockedPackage) {
            $this->backup->addFile($this->packageFile($blockedPackage));
        }
        $this->addInstallBackup($this->backup, $install);
    }

    public function exec(IOInterface $io): void
    {
        $this->backup->backup();
        parent::exec($io);
        $this->backup->clean();
    }

    public function undo(IOInterface $io): void
    {
        $this->backup->restore();
        parent::undo($io);
    }
}
