<?php

namespace SteadyUa\Unicorn\Tests\Integration;

use SteadyUa\Unicorn\MonorepoLock;

class InstallCommandTest extends IntegrationTestCase
{
    public function testUniInstallCreatesSymlinks()
    {
        // Act
        $process = $this->runComposerCommand(['uni:install']);

        // Assert
        $this->assertTrue($process->isSuccessful(), "Command failed. Output: \n" . $process->getErrorOutput() . "\n" . $process->getOutput());
        
        // Assert vendor exists
        $this->assertDirectoryExists($this->fixtureDir . '/vendor');
        
        // Assert logger and database symlinks exist in web app
        $webVendorLoggerPath = $this->fixtureDir . '/apps/web/vendor/demo/logger';
        $this->assertTrue(is_link($webVendorLoggerPath), 'Logger should be symlinked in web vendor');
        
        $webVendorDatabasePath = $this->fixtureDir . '/apps/web/vendor/demo/database';
        $this->assertTrue(is_link($webVendorDatabasePath), 'Database should be symlinked in web vendor');
    }

    public function testFailedPackageRollsBackAllPackages(): void
    {
        $install = $this->runComposerCommand(['uni:install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());
        $webDir = $this->fixtureDir . '/apps/web';
        $workerDir = $this->fixtureDir . '/apps/worker';
        file_put_contents($webDir . '/vendor/marker', 'old');
        // a package that installs fine is rolled back too
        file_put_contents($workerDir . '/vendor/marker', 'old');
        $lock = file_get_contents($webDir . '/composer.lock');
        $this->breakPackageInstall('apps/web');

        $process = $this->runComposerCommand(['uni:install']);

        $this->assertFalse($process->isSuccessful());
        $this->assertFileExists($webDir . '/vendor/marker', $process->getErrorOutput() . $process->getOutput());
        $this->assertFileExists($webDir . '/vendor/autoload.php');
        $this->assertSame($lock, file_get_contents($webDir . '/composer.lock'));
        $this->assertSame([], glob($webDir . '/*.bak'));
        $this->assertFileExists($workerDir . '/vendor/marker');
        $this->assertSame([], glob($workerDir . '/*.bak'));
    }

    public function testRefusesToRunWhileAnotherCommandHoldsTheLock(): void
    {
        $install = $this->runComposerCommand(['uni:install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());
        $webDir = $this->fixtureDir . '/apps/web';
        file_put_contents($webDir . '/vendor/marker', 'old');

        $lock = new MonorepoLock($this->fixtureDir);
        $this->assertTrue($lock->acquire());
        try {
            $process = $this->runComposerCommand(['uni:install']);
        } finally {
            $lock->release();
        }

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('Another unicorn command', $process->getErrorOutput());
        $this->assertFileExists($webDir . '/vendor/marker', 'nothing must be reinstalled');
        $this->assertSame([], glob($webDir . '/*.bak'));
    }
}
