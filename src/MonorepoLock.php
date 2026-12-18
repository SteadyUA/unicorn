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
 *
 * Disabled on Windows: child processes inherit the handle there, so a daemon started by a script
 * would keep the monorepo locked after the command has finished.
 */
class MonorepoLock
{
    private string $file;
    private bool $enabled;

    /** @var resource|null */
    private $handle = null;

    public function __construct(string $monorepoDir, ?bool $enabled = null)
    {
        $dir = realpath($monorepoDir) ?: $monorepoDir;
        $this->file = sys_get_temp_dir() . '/unicorn-' . md5($dir) . '.lock';
        $this->enabled = $enabled ?? !Platform::isWindows();
    }

    /**
     * @return bool false if another process holds the lock
     * @throws RuntimeException if the lock file cannot be opened
     */
    public function acquire(): bool
    {
        if (!$this->enabled || $this->handle) {
            return true;
        }
        $handle = $this->open();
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
     *
     * @throws RuntimeException if the lock file cannot be opened
     */
    public function isLocked(): bool
    {
        if (!$this->enabled || $this->handle || !file_exists($this->file)) {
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

    /**
     * @return resource
     */
    private function open()
    {
        // e: child processes (composer, scripts, a daemon started by a script) must not inherit the lock
        $isNew = !file_exists($this->file);
        $handle = @fopen($this->file, 'ce');
        if ($handle !== false) {
            if ($isNew) {
                // the temp dir is shared: other users working in the same monorepo use the same file
                @chmod($this->file, 0666);
            }
            return $handle;
        }

        // created by another user without write access for us: flock() works on a read-only handle too
        $handle = @fopen($this->file, 're');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the lock file ' . $this->file . ': ' . (error_get_last()['message'] ?? ''));
        }

        return $handle;
    }
}
