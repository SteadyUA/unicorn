<?php

namespace SteadyUa\Unicorn\Action;

use Composer\Util\Filesystem;

class FileBackup
{
    /** @var array<string> */
    private array $files = [];

    /** @var array<string> */
    private array $moves = [];

    /** @var array<string, bool> path => existed before backup */
    private array $moved = [];

    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    private function backupPath(string $filePath): string
    {
        return $filePath . '.bak';
    }

    public function addFile(string $filePath): void
    {
        $this->files[$filePath] = $filePath;
    }

    /**
     * File or directory is moved to backup instead of copying
     */
    public function addMove(string $path): void
    {
        $this->moves[$path] = $path;
    }

    public function backup(): void
    {
        foreach ($this->files as $filePath) {
            $backupPath = $this->backupPath($filePath);
            if (file_exists($backupPath)) {
                unlink($backupPath);
            }
            if (file_exists($filePath)) {
                copy($filePath, $backupPath);
            }
        }

        foreach ($this->moves as $path) {
            $backupPath = $this->backupPath($path);
            $this->filesystem->remove($backupPath);
            $this->moved[$path] = file_exists($path);
            if ($this->moved[$path]) {
                $this->filesystem->rename($path, $backupPath);
            }
        }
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
