<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Util\Filesystem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SteadyUa\Unicorn\Action\AbstractAction;
use SteadyUa\Unicorn\Action\BackupAction;

class BackupActionTest extends TestCase
{
    private string $dir;
    private string $lockFile;
    private Package $package;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unicorn_backup_' . uniqid();
        mkdir($this->dir . '/pkg', 0777, true);
        $this->lockFile = $this->dir . '/composer.lock';
        file_put_contents($this->lockFile, 'original lock');
        file_put_contents($this->dir . '/pkg/composer.json', 'original json');

        $this->package = new Package('demo/pkg', '1.0.0.0', '1.0.0');
        $this->package->setDistUrl($this->dir . '/pkg');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->removeDirectory($this->dir);
    }

    public function testMonorepoLockIsRestoredOnFailure(): void
    {
        $result = $this->runChain(true);

        $this->assertSame(1, $result);
        $this->assertSame('original lock', file_get_contents($this->lockFile));
        $this->assertSame('original json', file_get_contents($this->dir . '/pkg/composer.json'));
        $this->assertFileDoesNotExist($this->lockFile . '.bak');
    }

    public function testMonorepoLockBackupIsCleanedOnSuccess(): void
    {
        $result = $this->runChain(false);

        $this->assertSame(0, $result);
        $this->assertSame('updated lock', file_get_contents($this->lockFile));
        $this->assertFileDoesNotExist($this->lockFile . '.bak');
    }

    private function runChain(bool $fail): int
    {
        $lockFile = $this->lockFile;
        $jsonFile = $this->dir . '/pkg/composer.json';
        $change = new class ($lockFile, $jsonFile, $fail) extends AbstractAction {
            public function __construct(private string $lock, private string $json, private bool $fail)
            {
            }

            public function exec(\Composer\IO\IOInterface $io): void
            {
                file_put_contents($this->lock, 'updated lock');
                file_put_contents($this->json, 'updated json');
                if ($this->fail) {
                    throw new RuntimeException('install failed');
                }
                parent::exec($io);
            }
        };

        $cmd = AbstractAction::emptyCmd();
        $backup = (new BackupAction())->addFiles($lockFile)->addPackageFiles([$this->package]);
        $cmd->setNext($backup)->setNext($change);

        return AbstractAction::runCmd($cmd, new NullIO());
    }
}
