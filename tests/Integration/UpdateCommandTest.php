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
}
