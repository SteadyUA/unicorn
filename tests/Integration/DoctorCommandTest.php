<?php

namespace SteadyUa\Unicorn\Tests\Integration;

use SteadyUa\Unicorn\MonorepoLock;
use Symfony\Component\Process\Process;

class DoctorCommandTest extends IntegrationTestCase
{
    public function testDoctorCommandInMonorepo()
    {
        // Add an orphaned package
        $orphanDir = $this->fixtureDir . '/packages/orphan';
        mkdir($orphanDir, 0777, true);
        file_put_contents($orphanDir . '/composer.json', json_encode([
            'name' => 'demo/orphan',
            'version' => '0.0.1',
            'type' => 'library'
        ]));

        // Add a misplaced folder
        $misplacedDir = $this->fixtureDir . '/apps/misplaced';
        mkdir($misplacedDir, 0777, true);
        file_put_contents($misplacedDir . '/package.json', '{}'); // No composer.json

        // Add a non-glob matching folder
        $nonGlobDir = $this->fixtureDir . '/apps/web/deep-folder';
        mkdir($nonGlobDir, 0777, true);

        try {
            $installProcess = $this->runComposerCommand(['uni:install']);
            if (!$installProcess->isSuccessful()) {
                $this->fail("Failed to install demo/orphan: " . $installProcess->getErrorOutput());
            }

            $process = $this->runComposerCommand(['uni:doctor', '-vvv']);
            
            $output = $process->getOutput() . $process->getErrorOutput();
            
            $this->assertTrue($process->isSuccessful(), "Doctor command failed. Output:\n" . $output);

            $this->assertStringContainsString('monorepo root composer.json is valid', $output);
            
            // Should find valid packages
            $this->assertStringContainsString('Found', $output);
            
            // Should find misplaced packages
            $this->assertStringContainsString('Invalid Package', $output);
            $this->assertStringContainsString('apps/misplaced', $output);
            
            // Should find orphans
            $this->assertStringContainsString('Orphan found', $output);
            $this->assertStringContainsString('demo/orphan', $output);
            
        } finally {
            // Clean up
            $this->removeDirectory($orphanDir);
            $this->removeDirectory($misplacedDir);
            $this->removeDirectory($nonGlobDir);
            $this->runComposerCommand(['uni:install']);
        }
    }

    public function testDoctorAcceptsPathRepositoryNames(): void
    {
        $file = $this->fixtureDir . '/composer.json';
        $json = json_decode(file_get_contents($file), true);
        $json['repositories'][] = ['type' => 'path', 'url' => './worker-media'];
        $json['repositories'][] = ['type' => 'path', 'url' => './.tools/*'];
        $json['repositories'][] = ['type' => 'path', 'url' => './missing-dir/*'];
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        mkdir($this->fixtureDir . '/worker-media');
        file_put_contents($this->fixtureDir . '/worker-media/composer.json', json_encode([
            'name' => 'demo/worker-media',
            'version' => '0.0.1',
            'type' => 'library',
        ]));
        mkdir($this->fixtureDir . '/.tools/lint', 0777, true);
        file_put_contents($this->fixtureDir . '/.tools/lint/composer.json', json_encode([
            'name' => 'demo/lint',
            'version' => '0.0.1',
            'type' => 'library',
        ]));

        $process = $this->runComposerCommand(['uni:doctor']);
        $output = $process->getOutput() . $process->getErrorOutput();

        $this->assertTrue($process->isSuccessful(), $output);
        $this->assertStringContainsString('monorepo root composer.json is valid', $output);
        $this->assertStringContainsString('Path ./worker-media: Found 1 valid packages', $output);
        $this->assertStringContainsString('Path ./.tools/*: Found 1 valid packages', $output);
        $this->assertStringContainsString('directory ./missing-dir of path repository ./missing-dir/* does not exist', $output);
        $this->assertStringNotContainsString('Misplaced Directory', $output);
    }

    public function testDoctorRejectsPathRepositoryOutsideRoot(): void
    {
        $file = $this->fixtureDir . '/composer.json';
        $json = json_decode(file_get_contents($file), true);
        $json['repositories'][] = ['type' => 'path', 'url' => '../elsewhere/*'];
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $process = $this->runComposerCommand(['uni:doctor']);
        $output = $process->getOutput() . $process->getErrorOutput();

        $this->assertFalse($process->isSuccessful(), $output);
        $this->assertStringContainsString('Invalid path repository url: ../elsewhere/*', $output);
    }

    public function testDoctorCommandOutsideMonorepo()
    {
        $tempDir = sys_get_temp_dir() . '/unicorn_test_outside_' . uniqid();
        mkdir($tempDir, 0777, true);

        try {
            $process = new Process(['composer', 'uni:doctor']);
            $process->setWorkingDirectory($tempDir);
            $process->setEnv(['COMPOSER_HOME' => $this->composerHome]);
            $process->run();
            
            $output = $process->getOutput() . $process->getErrorOutput();
            
            $this->assertTrue($process->isSuccessful(), "Doctor command failed outside monorepo.");
            $this->assertStringContainsString('Monorepo root not found', $output);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    public function testDoctorReportsLeftoverBackups(): void
    {
        $install = $this->runComposerCommand(['uni:install']);
        $this->assertTrue($install->isSuccessful(), $install->getErrorOutput() . $install->getOutput());

        $process = $this->runComposerCommand(['uni:doctor']);
        $this->assertStringContainsString('No leftover backups found', $process->getOutput());

        // as left by an interrupted command
        mkdir($this->fixtureDir . '/packages/logger/vendor.bak');
        file_put_contents($this->fixtureDir . '/composer.lock.bak', '{}');
        mkdir($this->fixtureDir . '/apps/web/vendor.install.bak');

        $process = $this->runComposerCommand(['uni:doctor']);
        $output = $process->getOutput();
        $this->assertTrue($process->isSuccessful(), $output . $process->getErrorOutput());
        $this->assertStringContainsString('Leftover backup: ./packages/logger/vendor.bak', $output);
        $this->assertStringContainsString('Leftover backup: ./composer.lock.bak', $output);
        $this->assertStringContainsString('Leftover backup: ./apps/web/vendor.install.bak', $output);
        $this->assertStringContainsString('run uni:install without arguments', $output);
        $this->assertStringContainsString('uni:update or uni:version was interrupted', $output);
        $this->assertStringContainsString('left by an older plugin version', $output);

        // a running command keeps its backups
        $lock = new MonorepoLock($this->fixtureDir);
        $this->assertTrue($lock->acquire());
        try {
            $process = $this->runComposerCommand(['uni:doctor']);
        } finally {
            $lock->release();
        }
        $this->assertStringContainsString('another unicorn command is changing the monorepo', $process->getOutput());
        $this->assertStringNotContainsString('Leftover backup', $process->getOutput());
    }
}
