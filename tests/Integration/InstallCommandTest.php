<?php

namespace SteadyUa\Unicorn\Tests\Integration;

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

    public function testFailedPackageKeepsVendorAndLock(): void
    {
        $install = $this->runComposerCommand(['uni:install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());
        $webDir = $this->fixtureDir . '/apps/web';
        file_put_contents($webDir . '/vendor/marker', 'old');
        $lock = file_get_contents($webDir . '/composer.lock');
        $this->breakPackageInstall('apps/web');

        $process = $this->runComposerCommand(['uni:install']);

        $this->assertFalse($process->isSuccessful());
        $this->assertFileExists($webDir . '/vendor/marker', $process->getErrorOutput() . $process->getOutput());
        $this->assertFileExists($webDir . '/vendor/autoload.php');
        $this->assertSame($lock, file_get_contents($webDir . '/composer.lock'));
        $this->assertSame([], glob($webDir . '/*.bak'));
    }
}
