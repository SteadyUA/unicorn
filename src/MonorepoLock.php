<?php

namespace SteadyUa\Unicorn;

use Composer\Util\Platform;
use RuntimeException;

/**
 * Allows one command that changes the monorepo at a time. A nested or concurrent run would take
 * the backup of the running command for a leftover of an interrupted run and delete it.
 *
 * The lock is held on an open file, so the OS releases it when the process dies.
 * The file is kept in the temp dir: an empty monorepo vendor would look like an installed one.
 */
class MonorepoLock
{
    private string $file;

    /** @var resource|null */
    private $handle = null;

    public function __construct(string $monorepoDir)
    {
        $dir = realpath($monorepoDir) ?: $monorepoDir;
        $this->file = sys_get_temp_dir() . '/unicorn-' . md5($dir) . '.lock';
    }

    /**
     * @return bool false if another process holds the lock
     */
    public function acquire(): bool
    {
        if ($this->handle) {
            return true;
        }
        // e: child processes (composer, scripts, a daemon started by a script) must not inherit the lock
        $handle = fopen($this->file, Platform::isWindows() ? 'c' : 'ce');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the lock file: ' . $this->file);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * Whether another process holds the lock.
     */
    public function isLocked(): bool
    {
        if ($this->handle || !file_exists($this->file)) {
            return false;
        }
        if (!$this->acquire()) {
            return true;
        }
        $this->release();

        return false;
    }

    public function getFile(): string
    {
        return $this->file;
    }
}
