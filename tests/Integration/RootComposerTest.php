<?php

namespace SteadyUa\Unicorn\Tests\Integration;

use Symfony\Component\Process\Process;

/**
 * Native composer commands in the monorepo root and root require / require-dev / conflict.
 */
class RootComposerTest extends IntegrationTestCase
{
    public function testRootUpdateDoesNotRemoveMonorepoPackages(): void
    {
        $process = $this->runComposerCommand(['update', '--dry-run']);

        $this->assertSuccessful($process);
        $output = $process->getErrorOutput() . $process->getOutput();
        $this->assertStringNotContainsString('Removing', $output);
        $this->assertStringContainsString('Nothing to modify in lock file', $output);
    }

    public function testRootInstallInstallsMonorepo(): void
    {
        $process = $this->runComposerCommand(['install']);

        $this->assertSuccessful($process);
        $this->assertTrue(is_link($this->fixtureDir . '/vendor/demo/logger'));
        $this->assertDirectoryExists($this->fixtureDir . '/vendor/psr/log');
    }

    public function testRootRequireWritesRootComposerJson(): void
    {
        $process = $this->runComposerCommand(['require', 'psr/log:^3.0']);

        $this->assertSuccessful($process);
        $json = $this->readJson('composer.json');
        $this->assertSame('^3.0', $json['require']['psr/log'] ?? null);
        $this->assertSame('3.0.1', $this->lockedVersion('psr/log'));
        $this->assertNotNull($this->lockedVersion('demo/web'), 'Local packages must stay in the lock');

        $process = $this->runComposerCommand(['why', 'psr/log']);
        $this->assertStringContainsString('__root__', $process->getOutput());
    }

    public function testRootConflictRaisesTransitiveDependency(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));
        $this->assertSame('3.0.1', $this->lockedVersion('psr/log'));

        // logger allows newer versions, the root forbids the locked one
        $this->editJson('packages/logger/composer.json', fn (array $json) => array_replace_recursive(
            $json,
            ['require' => ['psr/log' => '^3.0']]
        ));
        $this->editJson('composer.json', fn (array $json) => $json + ['conflict' => ['psr/log' => '<3.0.2']]);

        // any package install refreshes the monorepo lock
        $process = $this->runComposerCommand(['install', '-d', 'apps/web']);

        $this->assertSuccessful($process);
        $locked = $this->lockedVersion('psr/log');
        $this->assertNotNull($locked);
        $this->assertTrue(version_compare($locked, '3.0.2', '>='), "psr/log $locked must be >= 3.0.2");
        $this->assertSame($locked, $this->lockedVersion('psr/log', 'apps/web/composer.lock'));
    }

    public function testChangedRootRequireRefreshesLockHash(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));
        $lockBefore = $this->readJson('composer.lock');

        // satisfied by the locked version: nothing to update, but the lock hash must follow
        $this->editJson('composer.json', fn (array $json) => $json + ['require' => ['psr/log' => '^3.0']]);

        $process = $this->runComposerCommand(['install', '-d', 'apps/web', '-vvv']);
        $this->assertSuccessful($process);
        $this->assertStringContainsString('isFresh: 0', $process->getOutput());

        $lockAfter = $this->readJson('composer.lock');
        $this->assertNotSame($lockBefore['content-hash'], $lockAfter['content-hash']);
        $this->assertSame('3.0.1', $this->lockedVersion('psr/log'));

        $process = $this->runComposerCommand(['install', '-d', 'apps/web', '-vvv']);
        $this->assertSuccessful($process);
        $this->assertStringContainsString('isFresh: 1', $process->getOutput());
    }

    public function testInitializationErrorAbortsRootCommand(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));

        file_put_contents($this->fixtureDir . '/packages/utils/composer.json', '{ broken');
        $process = $this->runComposerCommand(['update']);

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('Initialization error', $process->getErrorOutput());
        $this->assertTrue(is_link($this->fixtureDir . '/vendor/demo/logger'), 'vendor must stay untouched');
    }

    public function testRootInstallRefreshesLockWithLocalPackageChanges(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));
        $this->changeLoggerScript();

        $process = $this->runComposerCommand(['install']);

        $this->assertSuccessful($process);
        $this->assertStringNotContainsString('lock file is not up to date', $process->getErrorOutput());
        $this->assertLockHasChangedLoggerScript(true);
    }

    /**
     * The command is detected by its resolved name: abbreviations and options before it work.
     */
    public function testCommandIsDetectedByResolvedName(): void
    {
        $this->assertSuccessful($this->runComposerCommand(['install']));
        $this->changeLoggerScript();

        // "upd" = update: resolves itself, the dry run must not touch the lock
        $this->assertSuccessful($this->runComposerCommand(['upd', '--dry-run']));
        $this->assertLockHasChangedLoggerScript(false);

        // uni command with an option before it refreshes the lock
        $this->assertSuccessful($this->runComposerCommand(['-v', 'uni:show']));
        $this->assertLockHasChangedLoggerScript(true);
    }

    public function testDoctorRunsWhenMonorepoModelFails(): void
    {
        file_put_contents($this->fixtureDir . '/packages/utils/composer.json', '{ broken');

        $process = $this->runComposerCommand(['uni:doctor']);

        $this->assertStringNotContainsString('Initialization error', $process->getErrorOutput());
        $this->assertStringContainsString(
            'Invalid Package: Directory ./packages/utils',
            $process->getOutput() . $process->getErrorOutput()
        );
    }

    private function changeLoggerScript(): void
    {
        $this->editJson('packages/logger/composer.json', function (array $json) {
            $json['scripts']['test'] = "echo 'changed'";
            return $json;
        });
    }

    private function assertLockHasChangedLoggerScript(bool $expected): void
    {
        $lock = $this->readJson('composer.lock');
        foreach ($lock['packages'] as $package) {
            if ($package['name'] === 'demo/logger') {
                $this->assertSame(
                    $expected,
                    ($package['scripts']['test'] ?? null) === ["echo 'changed'"],
                    $expected ? 'lock must be refreshed' : 'lock must not be refreshed'
                );
                return;
            }
        }
        $this->fail('demo/logger is not in the lock');
    }

    private function assertSuccessful(Process $process): void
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

    private function editJson(string $file, callable $edit): void
    {
        file_put_contents(
            $this->fixtureDir . '/' . $file,
            json_encode($edit($this->readJson($file)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    private function lockedVersion(string $name, string $lockFile = 'composer.lock'): ?string
    {
        $lock = $this->readJson($lockFile);
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            if ($package['name'] === $name) {
                return $package['version'];
            }
        }

        return null;
    }
}
