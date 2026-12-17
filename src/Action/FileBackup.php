<?php

namespace SteadyUa\Unicorn\Action;

use Composer\Util\Filesystem;

class FileBackup
{
    /** @var array<string> */
    private array $files = [];

    /** @var array<string[]> paths that are backed up and recovered together */
    private array $moveGroups = [];

    /** @var array<string, bool> path => existed before backup */
    private array $moved = [];

    private string $suffix;
    private Filesystem $filesystem;

    /**
     * @param string $suffix nested backups of the same paths must use different suffixes
     */
    public function __construct(string $suffix = '.bak')
    {
        $this->suffix = $suffix;
        $this->filesystem = new Filesystem();
    }

    private function backupPath(string $filePath): string
    {
        return $filePath . $this->suffix;
    }

    public function addFile(string $filePath): void
    {
        $this->files[$filePath] = $filePath;
    }

    /**
     * Files or directories are moved to backup instead of copying.
     * Paths of one call belong together (e.g. vendor and composer.lock), the main one goes first.
     */
    public function addMove(string ...$paths): void
    {
        $this->moveGroups[$paths[0]] = $paths;
    }

    public function backup(): void
    {
        foreach ($this->files as $filePath) {
            $backupPath = $this->backupPath($filePath);
            if (file_exists($filePath)) {
                copy($filePath, $backupPath);
            } elseif (file_exists($backupPath)) {
                // left by an interrupted run, the only remaining copy
                copy($backupPath, $filePath);
            }
        }

        foreach ($this->moveGroups as $paths) {
            $this->recover($paths);
            foreach ($paths as $path) {
                $existed = file_exists($path);
                if ($existed) {
                    $this->filesystem->rename($path, $this->backupPath($path));
                }
                $this->moved[$path] = $existed;
            }
        }
    }

    /**
     * Handles the backup left by an interrupted run: it is put back, unless the main path is complete.
     *
     * @param string[] $paths
     */
    private function recover(array $paths): void
    {
        $isComplete = $this->isComplete($paths[0]);
        foreach ($paths as $path) {
            $backupPath = $this->backupPath($path);
            if (!file_exists($backupPath)) {
                continue;
            }
            if ($isComplete) {
                $this->filesystem->remove($backupPath);
            } else {
                $this->filesystem->remove($path);
                $this->filesystem->rename($backupPath, $path);
            }
        }
    }

    /**
     * Composer writes vendor/autoload.php last, without it the installation was interrupted.
     */
    private function isComplete(string $path): bool
    {
        return is_dir($path) ? file_exists($path . '/autoload.php') : file_exists($path);
    }

    public function restore(): void
    {
        foreach ($this->files as $filePath) {
            $backupPath = $this->backupPath($filePath);
            if (file_exists($backupPath)) {
                if (file_exists($filePath)) {
                    unlink($filePath);
                }
                rename($backupPath, $filePath);
            }
        }

        foreach ($this->moved as $path => $existed) {
            $backupPath = $this->backupPath($path);
            if ($existed && !file_exists($backupPath)) {
                continue;
            }
            $this->filesystem->remove($path);
            if ($existed) {
                $this->filesystem->rename($backupPath, $path);
            }
        }
        $this->moved = [];
    }

    public function clean(): void
    {
        foreach ($this->files as $filePath) {
            $backupPath = $this->backupPath($filePath);
            if (file_exists($backupPath)) {
                unlink($backupPath);
            }
        }

        foreach ($this->moved as $path => $existed) {
            $this->filesystem->remove($this->backupPath($path));
        }
        $this->moved = [];
    }
}
