<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\Package\CompletePackage;
use Composer\Util\Filesystem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SteadyUa\Unicorn\Action\AbstractAction;
use SteadyUa\Unicorn\Action\BackupAction;
use SteadyUa\Unicorn\Action\InstalledHookAction;
use SteadyUa\Unicorn\Utils;
use Symfony\Component\Console\Output\NullOutput;

/**
 * The end of a chain: the backup is removed, then the post-uni-install hook runs. Neither undoes the chain.
 */
class ChainTest extends TestCase
{
    private string $dir;
    private BufferIO $io;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unicorn_chain_' . uniqid();
        mkdir($this->dir . '/pkg/vendor', 0777, true);
        file_put_contents($this->dir . '/pkg/vendor/autoload.php', 'old');
        $this->io = new BufferIO();
    }

    protected function tearDown(): void
    {
        @chmod($this->dir . '/pkg', 0777);
        (new Filesystem())->removeDirectory($this->dir);
    }

    public function testHookRunsAfterBackupIsRemoved(): void
    {
        $package = $this->package('test ! -e vendor.bak && touch hook-ran');
        $hook = new InstalledHookAction(new Utils($this->io, new NullOutput()), [$package]);

        $result = $this->runChain($hook, $this->install());

        $this->assertSame(0, $result, $this->io->getOutput());
        $this->assertFalse($hook->isFailed());
        $this->assertFileExists($this->dir . '/pkg/hook-ran');
    }

    public function testHookDoesNotRunIfChainFails(): void
    {
        $package = $this->package('touch hook-ran');
        $hook = new InstalledHookAction(new Utils($this->io, new NullOutput()), [$package]);

        $result = $this->runChain($hook, $this->install(true));

        $this->assertSame(1, $result);
        $this->assertFileDoesNotExist($this->dir . '/pkg/hook-ran');
        $this->assertSame('old', file_get_contents($this->dir . '/pkg/vendor/autoload.php'));
    }

    public function testFailedHookDoesNotUndo(): void
    {
        $package = $this->package('touch hook-ran');
        // the hook cannot even start in a missing directory
        $package->setDistUrl($this->dir . '/missing');
        $hook = new InstalledHookAction(new Utils($this->io, new NullOutput()), [$package]);

        $result = $this->runChain($hook, $this->install());

        $this->assertSame(0, $result, $this->io->getOutput());
        $this->assertTrue($hook->isFailed());
        $this->assertStringContainsString('installed, but post-uni-install failed', $this->io->getOutput());
        $this->assertStringNotContainsString('undo changes', $this->io->getOutput());
        $this->assertSame('new', file_get_contents($this->dir . '/pkg/vendor/autoload.php'));
    }

    public function testBackupThatCannotBeRemovedDoesNotUndo(): void
    {
        $hook = new InstalledHookAction(new Utils($this->io, new NullOutput()), []);
        $install = $this->install();
        $lockDir = new class ($this->dir . '/pkg') extends AbstractAction {
            public function __construct(private string $dir)
            {
            }

            public function exec(IOInterface $io): void
            {
                parent::exec($io);
                chmod($this->dir, 0555); // vendor.bak cannot be removed
            }
        };
        $lockDir->setNext($install);

        $result = $this->runChain($hook, $lockDir);

        $this->assertSame(0, $result, $this->io->getOutput());
        $this->assertStringContainsString('The backup is not removed', $this->io->getOutput());
        $this->assertStringNotContainsString('undo changes', $this->io->getOutput());
        $this->assertSame('new', file_get_contents($this->dir . '/pkg/vendor/autoload.php'));
    }

    private function runChain(InstalledHookAction $hook, AbstractAction $next): int
    {
        $package = new CompletePackage('demo/pkg', '1.0.0.0', '1.0.0');
        $package->setDistUrl($this->dir . '/pkg');
        $cmd = AbstractAction::emptyCmd();
        $cmd->setNext($hook)
            ->setNext((new BackupAction())->addInstall([$package]))
            ->setNext($next);

        return AbstractAction::runCmd($cmd, $this->io);
    }

    /** Writes a new vendor, as composer install does */
    private function install(bool $fail = false): AbstractAction
    {
        return new class ($this->dir . '/pkg', $fail) extends AbstractAction {
            public function __construct(private string $dir, private bool $fail)
            {
            }

            public function exec(IOInterface $io): void
            {
                mkdir($this->dir . '/vendor');
                file_put_contents($this->dir . '/vendor/autoload.php', 'new');
                if ($this->fail) {
                    throw new RuntimeException('install failed');
                }
                parent::exec($io);
            }
        };
    }

    private function package(string $script): CompletePackage
    {
        $package = new CompletePackage('demo/pkg', '1.0.0.0', '1.0.0');
        $package->setDistUrl($this->dir . '/pkg');
        $package->setScripts([InstalledHookAction::SCRIPT => [$script]]);
        // the hook runs through composer run
        file_put_contents($this->dir . '/pkg/composer.json', json_encode([
            'name' => 'demo/pkg',
            'scripts' => [InstalledHookAction::SCRIPT => $script],
        ]));

        return $package;
    }
}
