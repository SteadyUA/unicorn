<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;

class ReqBackupAction extends AbstractAction
{
    private FileBackup $backup;

    /**
     * @param array $changes
     * @param PackageInterface[] $install packages whose vendor and composer.lock are moved to backup
     * @param string|null $monorepoLockFile monorepo composer.lock, copied to backup
     * @param string[] $files other files copied to backup (e.g. the monorepo root composer.json)
     */
    public function __construct(
        array $changes,
        array $install,
        ?string $monorepoLockFile = null,
        array $files = []
    ) {
        $this->backup = new FileBackup();
        if ($monorepoLockFile !== null) {
            $this->backup->addFile($monorepoLockFile);
        }
        foreach ($files as $file) {
            $this->backup->addFile($file);
        }
        foreach ($changes as $change) {
            $this->backup->addFile($this->packageFile($change['pkg']));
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
