<?php

namespace SteadyUa\Unicorn\Tests\Integration;

class UpdateCommandTest extends IntegrationTestCase
{
    public function testUniUpdateRestoresMonorepoLockOnFailure(): void
    {
        // post-update-scripts runs after the monorepo lock is updated, its failure triggers the rollback
        $loggerJsonPath = $this->fixtureDir . '/packages/logger/composer.json';
        file_put_contents($loggerJsonPath, str_replace(
            '"test": "echo \'Testing Logger...\'"',
            '"test": "exit 1"',
            file_get_contents($loggerJsonPath)
        ));
        $loggerJson = file_get_contents($loggerJsonPath);

        // a package install refreshes the monorepo lock with the changed logger composer.json
        $install = $this->runComposerCommand(['install', '-d', 'packages/logger']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());
        $lockPath = $this->fixtureDir . '/composer.lock';
        $lock = file_get_contents($lockPath);

        $process = $this->runComposerCommand(['uni:update', 'psr/log:3.0.2']);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertFalse($process->isSuccessful(), "Command must fail. Output: \n" . $output);
        $this->assertStringContainsString('undo changes', $output);
        $this->assertStringNotContainsString('stopped', $output, 'undo must succeed');

        $this->assertSame($loggerJson, file_get_contents($loggerJsonPath));
        $this->assertSame($lock, file_get_contents($lockPath), 'monorepo composer.lock must be restored');
        $this->assertFileDoesNotExist($lockPath . '.bak');
        $this->assertSame('3.0.1', $this->installedVersion('psr/log'), 'monorepo vendor must match the restored lock');
    }

    public function testUniUpdateCleansMonorepoLockBackupOnSuccess(): void
    {
        $install = $this->runComposerCommand(['install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());

        $process = $this->runComposerCommand(['uni:update', 'psr/log:3.0.2']);

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
        $this->assertFileDoesNotExist($this->fixtureDir . '/composer.lock.bak');
        $this->assertSame('3.0.2', $this->installedVersion('psr/log'));
    }

    public function testTransitivePackageWithoutRootFlagFails(): void
    {
        $this->requireFilesystemInLogger();
        $rootJson = file_get_contents($this->fixtureDir . '/composer.json');

        $process = $this->runComposerCommand(['uni:update', '-n', 'symfony/polyfill-ctype:^1.0']);

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('--root or --conflict', $process->getErrorOutput());
        $this->assertSame($rootJson, file_get_contents($this->fixtureDir . '/composer.json'));
    }

    public function testConflictFlagWritesFloorToRoot(): void
    {
        $this->requireFilesystemInLogger();

        $process = $this->runComposerCommand(['uni:update', '--conflict', 'symfony/polyfill-ctype:^1.0']);

        $this->assertSuccessful($process);
        $json = $this->readJson('composer.json');
        $this->assertSame(['symfony/polyfill-ctype' => '<1'], $json['conflict'] ?? null);
        $this->assertArrayNotHasKey('require', $json, 'conflict must not add a dependency');
        // dependents of the transitive package are reinstalled: logger and everything using it
        $this->assertStringContainsString('installing packages: demo/logger', $process->getOutput());
        $this->assertFileDoesNotExist($this->fixtureDir . '/composer.json.bak');
    }

    public function testRootFlagAddsNewPackageToRoot(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));

        $process = $this->runComposerCommand(['uni:update', '--root', 'psr/container:^2.0']);

        $this->assertSuccessful($process);
        $this->assertSame('^2.0', $this->readJson('composer.json')['require']['psr/container'] ?? null);
        $this->assertNotNull($this->installedVersion('psr/container'));
    }

    public function testExistingRootEntryIsUpdatedWithoutFlag(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));
        $this->assertSuccessful($this->runComposerCommand(['uni:update', '--root', 'psr/container:^2.0']));

        $process = $this->runComposerCommand(['uni:update', '-n', 'psr/container:^2.0.2']);

        $this->assertSuccessful($process);
        $this->assertSame('^2.0.2', $this->readJson('composer.json')['require']['psr/container'] ?? null);
    }

    public function testRootFlagWithLocalDependentsUpdatesBoth(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));

        $process = $this->runComposerCommand(['uni:update', '--root', 'psr/log:^3.0']);

        $this->assertSuccessful($process);
        $this->assertSame('^3.0', $this->readJson('composer.json')['require']['psr/log'] ?? null);
        $this->assertSame('^3.0', $this->readJson('packages/logger/composer.json')['require']['psr/log'] ?? null);
    }

    public function testUnknownPackageWithoutVersionFails(): void
    {
        $process = $this->runComposerCommand(['uni:update', '--root', 'psr/container']);

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('specify a version constraint', $process->getErrorOutput());
    }

    /** symfony/polyfill-ctype becomes a transitive dependency: logger -> symfony/filesystem -> polyfill-ctype */
    private function requireFilesystemInLogger(): void
    {
        $file = $this->fixtureDir . '/packages/logger/composer.json';
        $json = json_decode(file_get_contents($file), true);
        $json['require']['symfony/filesystem'] = '^6.4';
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $this->assertSuccessful($this->runComposerCommand(['install']));
    }

    private function assertSuccessful(\Symfony\Component\Process\Process $process): void
    {
        $this->assertTrue(
            $process->isSuccessful(),
            "Command failed. Output: \n" . $process->getErrorOutput() . "\n" . $process->getOutput()
        );
    }

    private function readJson(string $file): array
    {
        return json_decode(file_get_contents($this->fixtureDir . '/' . $file), true);
    }

    private function installedVersion(string $name): ?string
    {
        $installed = json_decode(
            file_get_contents($this->fixtureDir . '/vendor/composer/installed.json'),
            true
        );
        foreach ($installed['packages'] ?? $installed as $package) {
            if ($package['name'] === $name) {
                return $package['version'];
            }
        }

        return null;
    }

    public function testRollbackRestoresVendorOfPackageInstalledByNestedUniInstall(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['uni:install']));
        $loggerDir = $this->fixtureDir . '/packages/logger';
        file_put_contents($loggerDir . '/vendor/marker', 'old');
        $loggerLock = file_get_contents($loggerDir . '/composer.lock');
        // the nested uni:install of logger succeeds, the following install of its dependent fails
        $this->breakPackageInstall('apps/web');
        $this->assertSuccessful($this->runComposerCommand(['install']));

        $process = $this->runComposerCommand(['uni:update', 'demo/logger:^1.0.0']);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertFalse($process->isSuccessful(), $output);
        $this->assertMatchesRegularExpression('/installing packages:.*demo\/logger/', $output);
        $this->assertStringContainsString('undo changes', $output);
        $this->assertStringNotContainsString('stopped', $output);
        $this->assertFileExists($loggerDir . '/vendor/marker', 'the backup of the outer command must survive' . "\n" . $output);
        $this->assertSame($loggerLock, file_get_contents($loggerDir . '/composer.lock'));
        $this->assertSame([], glob($loggerDir . '/*.bak'));
    }

    public function testScriptCannotRunUniInstallDuringUpdate(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['uni:install']));
        $loggerDir = $this->fixtureDir . '/packages/logger';
        file_put_contents($loggerDir . '/vendor/marker', 'old');
        // post-update-scripts run "test" in the updated packages
        $file = $loggerDir . '/composer.json';
        $json = json_decode(file_get_contents($file), true);
        $json['scripts']['test'] = 'composer uni:install demo/logger';
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->assertSuccessful($this->runComposerCommand(['install']));

        $process = $this->runComposerCommand(['uni:update', 'demo/logger:^1.0.0']);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertFalse($process->isSuccessful(), $output);
        $this->assertStringContainsString('Another unicorn command', $output);
        $this->assertStringContainsString('undo changes', $output);
        $this->assertStringNotContainsString('stopped', $output);
        $this->assertFileExists($loggerDir . '/vendor/marker', 'the backup of the outer command must survive' . "\n" . $output);
        $this->assertSame([], glob($loggerDir . '/*.bak'));
    }

    public function testInstalledHookRunsForReinstalledPackages(): void
    {
        $this->setPackageScript('apps/web', 'post-uni-install', 'touch hook-ran');
        $this->setPackageScript('packages/utils', 'post-uni-install', 'touch hook-ran');
        $this->assertSuccessful($this->runComposerCommand(['uni:install']));
        @unlink($this->fixtureDir . '/apps/web/hook-ran');
        @unlink($this->fixtureDir . '/packages/utils/hook-ran');

        $process = $this->runComposerCommand(['uni:update', 'demo/logger:^1.0.0']);

        $this->assertSuccessful($process);
        $this->assertFileExists($this->fixtureDir . '/apps/web/hook-ran');
        $this->assertFileDoesNotExist($this->fixtureDir . '/packages/utils/hook-ran', 'utils is not reinstalled');
    }

    public function testRollbackKeepsVendorOfPackages(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['uni:install']));
        $packages = ['apps/web', 'apps/worker', 'packages/database', 'packages/logger', 'packages/utils'];
        foreach ($packages as $package) {
            file_put_contents($this->fixtureDir . '/' . $package . '/vendor/marker', 'old');
        }
        // the package cannot be reinstalled at all, neither by the update nor by the rollback
        $this->breakPackageInstall('packages/logger');
        $this->assertSuccessful($this->runComposerCommand(['install']));

        // a local package is installed with uni:install first
        $process = $this->runComposerCommand(['uni:update', 'demo/logger:^1.0.0']);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertFalse($process->isSuccessful(), $output);
        $this->assertStringContainsString('undo changes', $output);
        $this->assertStringNotContainsString('stopped', $output);
        foreach ($packages as $package) {
            $dir = $this->fixtureDir . '/' . $package;
            $this->assertFileExists($dir . '/vendor/marker', $package . "\n" . $output);
            $this->assertSame([], glob($dir . '/*.bak'), $package);
        }
    }
}
