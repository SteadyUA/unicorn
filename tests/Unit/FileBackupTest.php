<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\Util\Filesystem;
use PHPUnit\Framework\TestCase;
use SteadyUa\Unicorn\Action\FileBackup;

class FileBackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unicorn_file_backup_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->removeDirectory($this->dir);
    }

    public function testInterruptedBackupIsNotLost(): void
    {
        $this->writeInstall('old');
        $this->backup()->backup(); // interrupted: neither clean() nor restore()
        $this->assertDirectoryDoesNotExist($this->dir . '/vendor');

        $backup = $this->backup();
        $backup->backup();
        $backup->restore();

        $this->assertInstall('old');
    }

    public function testPartialInstallIsReplacedWithInterruptedBackup(): void
    {
        $this->writeInstall('old');
        $this->backup()->backup();
        mkdir($this->dir . '/vendor'); // no autoload.php
        file_put_contents($this->dir . '/composer.lock', 'partial');

        $backup = $this->backup();
        $backup->backup();
        $backup->restore();

        $this->assertInstall('old');
    }

    public function testStaleBackupDoesNotReplaceCompleteInstall(): void
    {
        $this->writeInstall('old');
        $this->backup()->backup();
        $this->writeInstall('new');

        $backup = $this->backup();
        $backup->backup();
        $backup->restore();

        $this->assertInstall('new');
    }

    public function testNestedBackupsWithDifferentSuffixes(): void
    {
        $this->writeInstall('old');
        $outer = $this->backup();
        $outer->backup();

        $inner = $this->backup('.install.bak');
        $inner->backup();
        $this->writeInstall('new');
        $inner->clean();

        $outer->restore();

        $this->assertInstall('old');
    }

    public function testMissingCopiedFileIsTakenFromInterruptedBackup(): void
    {
        $file = $this->dir . '/composer.json';
        file_put_contents($file . '.bak', 'original');

        $backup = new FileBackup();
        $backup->addFile($file);
        $backup->backup();

        $this->assertSame('original', file_get_contents($file));
    }

    private function backup(string $suffix = '.bak'): FileBackup
    {
        $backup = new FileBackup($suffix);
        $backup->addMove($this->dir . '/vendor', $this->dir . '/composer.lock');

        return $backup;
    }

    private function writeInstall(string $content): void
    {
        mkdir($this->dir . '/vendor');
        file_put_contents($this->dir . '/vendor/autoload.php', $content);
        file_put_contents($this->dir . '/composer.lock', $content);
    }

    private function assertInstall(string $content): void
    {
        $this->assertSame($content, file_get_contents($this->dir . '/vendor/autoload.php'));
        $this->assertSame($content, file_get_contents($this->dir . '/composer.lock'));
        $this->assertSame([], glob($this->dir . '/*.bak'));
    }
}
