<?php

namespace SteadyUa\Unicorn\Tests\Integration;

class VersionCommandTest extends IntegrationTestCase
{
    public function testUniVersionBumpsConstraint()
    {
        // For this test, we need a clean slate of composer.json files because the version command modifies them.
        // IntegrationTestCase isolates the global composer, but edits to tests/Fixtures/demo/composer.json will persist on the git tree.
        // To avoid polluting the repository, let's copy the entire demo directory to a temp location for this test!

        $tempFixtureDir = sys_get_temp_dir() . '/unicorn_demo_' . uniqid();
        $this->copyDirectory($this->fixtureDir, $tempFixtureDir);

        // Change fixture directory for this test
        $originalFixtureDir = $this->fixtureDir;
        $this->fixtureDir = $tempFixtureDir;

        try {
            // Act: Run uni:version inside packages/logger
            $process = $this->runComposerCommand(['uni:version', 'minor', '-d', 'packages/logger']);

            // Assert
            $this->assertTrue($process->isSuccessful(), "Command failed. Output: \n" . $process->getErrorOutput() . "\n" . $process->getOutput());
            
            $output = $process->getOutput() . $process->getErrorOutput();
            $this->assertStringContainsString('demo/logger', $output);

        } finally {
            // Restore original fixture dir
            $this->fixtureDir = $originalFixtureDir;
            $this->removeDirectory($tempFixtureDir);
        }
    }

    public function testUniVersionRestoresVendorAndLockOnFailure()
    {
        $tempFixtureDir = sys_get_temp_dir() . '/unicorn_demo_' . uniqid();
        $this->copyDirectory($this->fixtureDir, $tempFixtureDir);

        $originalFixtureDir = $this->fixtureDir;
        $this->fixtureDir = $tempFixtureDir;

        try {
            // Arrange: markers in vendor and composer.lock, which must survive the rollback
            $packages = ['packages/logger', 'packages/database'];
            foreach ($packages as $package) {
                $dir = $tempFixtureDir . '/' . $package;
                mkdir($dir . '/vendor');
                file_put_contents($dir . '/vendor/marker', $package);
                file_put_contents($dir . '/composer.lock', $this->lockMarker($package));
            }

            // post-update-scripts runs after install, its failure triggers the rollback
            $loggerJsonPath = $tempFixtureDir . '/packages/logger/composer.json';
            $loggerJson = str_replace(
                '"test": "echo \'Testing Logger...\'"',
                '"test": "exit 1"',
                file_get_contents($loggerJsonPath)
            );
            file_put_contents($loggerJsonPath, $loggerJson);

            // Act
            $process = $this->runComposerCommand(['uni:version', 'minor', '-d', 'packages/logger']);

            // Assert
            $output = $process->getOutput() . $process->getErrorOutput();
            $this->assertFalse($process->isSuccessful(), "Command must fail. Output: \n" . $output);
            $this->assertStringContainsString('scripts failed', $output);
            $this->assertStringNotContainsString('installing after rollback', $output);

            $this->assertSame($loggerJson, file_get_contents($loggerJsonPath));
            foreach ($packages as $package) {
                $dir = $tempFixtureDir . '/' . $package;
                $this->assertSame($package, @file_get_contents($dir . '/vendor/marker'), "vendor of $package is not restored");
                $this->assertSame($this->lockMarker($package), file_get_contents($dir . '/composer.lock'));
                $this->assertFileDoesNotExist($dir . '/vendor.bak');
                $this->assertFileDoesNotExist($dir . '/composer.lock.bak');
            }

            // packages without vendor before the command must not get one installed
            $this->assertDirectoryDoesNotExist($tempFixtureDir . '/apps/web/vendor');
            $this->assertFileDoesNotExist($tempFixtureDir . '/apps/web/composer.lock');
        } finally {
            $this->fixtureDir = $originalFixtureDir;
            $this->removeDirectory($tempFixtureDir);
        }
    }

    private function lockMarker(string $package): string
    {
        return json_encode(['content-hash' => 'marker:' . $package, 'packages' => [], 'packages-dev' => []]);
    }

    private function copyDirectory(string $source, string $dest): void
    {
        mkdir($dest, 0777, true);
        foreach (
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            ) as $item
        ) {
            if ($item->isDir()) {
                mkdir($dest . DIRECTORY_SEPARATOR . $iterator->getSubPathname());
            } else {
                copy($item, $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathname());
            }
        }
    }

    public function testInstalledHookRunsForReinstalledPackages(): void
    {
        $this->setPackageScript('apps/web', 'post-uni-install', 'touch hook-ran');
        $this->setPackageScript('packages/utils', 'post-uni-install', 'touch hook-ran');
        $install = $this->runComposerCommand(['uni:install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());
        @unlink($this->fixtureDir . '/apps/web/hook-ran');
        @unlink($this->fixtureDir . '/packages/utils/hook-ran');

        $process = $this->runComposerCommand(['uni:version', 'minor', '-n', '-d', 'packages/logger']);

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
        $this->assertFileExists($this->fixtureDir . '/apps/web/hook-ran');
        $this->assertFileDoesNotExist($this->fixtureDir . '/packages/utils/hook-ran', 'utils is not reinstalled');
    }
}
