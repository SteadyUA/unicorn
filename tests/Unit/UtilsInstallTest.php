<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Util\Filesystem;
use Composer\Util\ProcessExecutor;
use PHPUnit\Framework\TestCase;
use SteadyUa\Unicorn\Action\AbstractAction;
use SteadyUa\Unicorn\Action\BackupAction;
use SteadyUa\Unicorn\Action\InstallAction;
use SteadyUa\Unicorn\Utils;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Runs against a fake composer executable that behaves according to the package directory name.
 */
class UtilsInstallTest extends TestCase
{
    private string $dir;
    private string $path;
    private int $timeout;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unicorn_install_' . uniqid();
        mkdir($this->dir . '/bin', 0777, true);
        file_put_contents($this->dir . '/bin/composer', <<<'SH'
            #!/bin/sh
            [ -e vendor ] && echo "vendor exists" && exit 1
            mkdir vendor
            case "$(basename "$PWD")" in
                fail*) echo "blocked by advisory"; exit 2;;
                slow*) exec sleep 30;;
            esac
            echo new > vendor/autoload.php
            echo new > composer.lock
            SH);
        chmod($this->dir . '/bin/composer', 0755);
        $this->path = getenv('PATH');
        $this->setPath($this->dir . '/bin:' . $this->path);
        $this->timeout = ProcessExecutor::getTimeout();
    }

    protected function tearDown(): void
    {
        $this->setPath($this->path);
        ProcessExecutor::setTimeout($this->timeout);
        (new Filesystem())->removeDirectory($this->dir);
    }

    public static function modes(): array
    {
        return ['async' => [true], 'sync' => [false]];
    }

    /** @dataProvider modes */
    public function testFailureIsReportedPerPackage(bool $async): void
    {
        $io = new BufferIO();
        $packages = [$this->package('ok', false), $this->package('fail', false)];

        $result = (new Utils($io, new NullOutput()))->install($packages, '', $async);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('blocked by advisory', $io->getOutput());
        $this->assertStringContainsString('demo/fail', $io->getOutput());
        $this->assertStringNotContainsString('demo/ok', $io->getOutput());
        $this->assertSame('new', trim(file_get_contents($this->dir . '/ok/vendor/autoload.php')));
    }

    /** @dataProvider modes */
    public function testTimeoutIsFailureOfOnePackage(bool $async): void
    {
        ProcessExecutor::setTimeout(1);
        $io = new BufferIO();
        $packages = [$this->package('slow', false), $this->package('ok', false)];

        $result = (new Utils($io, new NullOutput()))->install($packages, '', $async);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('exceeded the timeout', $io->getOutput());
        $this->assertSame('new', trim(file_get_contents($this->dir . '/ok/vendor/autoload.php')));
    }

    public function testMissingDirectoryIsFailureWithoutRunning(): void
    {
        $io = new BufferIO();
        $missing = new Package('demo/missing', '1.0.0.0', '1.0.0');
        $missing->setDistUrl($this->dir . '/missing');

        $result = (new Utils($io, new NullOutput()))->install([$missing, $this->package('ok', false)]);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('Directory not found', $io->getOutput());
        $this->assertFileDoesNotExist($this->dir . '/missing');
        $this->assertSame('new', trim(file_get_contents($this->dir . '/ok/vendor/autoload.php')));
    }

    /** @dataProvider modes */
    public function testChainRollsBackAllPackagesOnFailure(bool $async): void
    {
        $packages = [$this->package('ok'), $this->package('fail'), $this->package('ok2')];

        $result = $this->runChain($packages, $async);

        $this->assertSame(1, $result);
        foreach (['ok', 'fail', 'ok2'] as $name) {
            $this->assertInstalled($name, 'old');
        }
    }

    /** @dataProvider modes */
    public function testChainKeepsNewInstallOnSuccess(bool $async): void
    {
        $packages = [$this->package('ok'), $this->package('ok2')];

        $result = $this->runChain($packages, $async);

        $this->assertSame(0, $result);
        $this->assertInstalled('ok', 'new');
        $this->assertInstalled('ok2', 'new');
    }

    public function testChainWithMorePackagesThanParallelJobs(): void
    {
        $packages = [];
        for ($i = 0; $i < 25; $i++) {
            $packages[] = $this->package(($i % 5 ? 'ok' : 'fail') . $i);
        }

        $result = $this->runChain($packages, true);

        $this->assertSame(1, $result);
        for ($i = 0; $i < 25; $i++) {
            $this->assertInstalled(($i % 5 ? 'ok' : 'fail') . $i, 'old');
        }
    }

    /** @param Package[] $packages */
    private function runChain(array $packages, bool $async): int
    {
        $io = new BufferIO();
        $cmd = AbstractAction::emptyCmd();
        $cmd->setNext((new BackupAction())->addInstall($packages))
            ->setNext(new InstallAction(new Utils($io, new NullOutput()), $packages, $async));

        return AbstractAction::runCmd($cmd, $io);
    }

    private function package(string $name, bool $installed = true): Package
    {
        $dir = $this->dir . '/' . $name;
        mkdir($dir, 0777, true);
        if ($installed) {
            mkdir($dir . '/vendor');
            file_put_contents($dir . '/vendor/autoload.php', 'old');
            file_put_contents($dir . '/composer.lock', 'old');
        }
        $package = new Package('demo/' . $name, '1.0.0.0', '1.0.0');
        $package->setDistUrl($dir);

        return $package;
    }

    private function assertInstalled(string $name, string $content): void
    {
        $dir = $this->dir . '/' . $name;
        $this->assertSame($content, trim(file_get_contents($dir . '/vendor/autoload.php')), $name);
        $this->assertSame($content, trim(file_get_contents($dir . '/composer.lock')), $name);
        $this->assertSame([], glob($dir . '/*.bak'), $name);
    }

    private function setPath(string $path): void
    {
        putenv('PATH=' . $path);
        $_SERVER['PATH'] = $_ENV['PATH'] = $path;
    }
}
