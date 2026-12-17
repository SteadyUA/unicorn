<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Util\Filesystem;
use Composer\Util\ProcessExecutor;
use PHPUnit\Framework\TestCase;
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
    public function testOnlyFailedPackageIsRestored(bool $async): void
    {
        $io = new BufferIO();
        $packages = [$this->package('ok'), $this->package('fail')];

        $result = (new Utils($io, new NullOutput()))->install($packages, '', $async);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('blocked by advisory', $io->getOutput());
        $this->assertInstalled('ok', 'new');
        $this->assertInstalled('fail', 'old');
    }

    /** @dataProvider modes */
    public function testTimeoutIsFailureOfOnePackage(bool $async): void
    {
        ProcessExecutor::setTimeout(1);
        $io = new BufferIO();
        $packages = [$this->package('slow'), $this->package('ok')];

        $result = (new Utils($io, new NullOutput()))->install($packages, '', $async);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('exceeded the timeout', $io->getOutput());
        $this->assertInstalled('slow', 'old');
        $this->assertInstalled('ok', 'new');
    }

    public function testMorePackagesThanParallelJobs(): void
    {
        $packages = [];
        for ($i = 0; $i < 25; $i++) {
            $packages[] = $this->package(($i % 5 ? 'ok' : 'fail') . $i);
        }

        $result = (new Utils(new BufferIO(), new NullOutput()))->install($packages);

        $this->assertSame(1, $result);
        for ($i = 0; $i < 25; $i++) {
            $this->assertInstalled(($i % 5 ? 'ok' : 'fail') . $i, $i % 5 ? 'new' : 'old');
        }
    }

    private function package(string $name): Package
    {
        $dir = $this->dir . '/' . $name;
        mkdir($dir . '/vendor', 0777, true);
        file_put_contents($dir . '/vendor/autoload.php', 'old');
        file_put_contents($dir . '/composer.lock', 'old');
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
