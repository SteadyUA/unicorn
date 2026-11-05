<?php

namespace SteadyUa\Unicorn\Tests\Integration;

use Symfony\Component\Process\Process;

class SplitCommandTest extends IntegrationTestCase
{
    private string $tempDir;
    private string $remoteDir;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->tempDir = sys_get_temp_dir() . '/unicorn_split_test_' . uniqid();
        $this->remoteDir = sys_get_temp_dir() . '/unicorn_logger_remote_' . uniqid() . '.git';

        $this->removeDirectory($this->tempDir);
        $this->removeDirectory($this->remoteDir);

        mkdir($this->tempDir, 0777, true);
        mkdir($this->remoteDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        $this->removeDirectory($this->remoteDir);
        parent::tearDown();
    }

    public function testSplitCommandSuccessfullySplitsAndTags()
    {
        $output = $this->runSplit(['remote-pattern' => 'file://' . $this->remoteDir]);

        $this->assertStringContainsString('Splitting demo/logger', $output);
        $this->assertStringContainsString('Pushing tag v1.0.0', $output);
        $this->assertStringContainsString('Success!', $output);

        // Verify remote repository received the branch and tag
        $process = new Process(['git', 'branch'], $this->remoteDir);
        $process->run();
        $this->assertStringContainsString('main', $process->getOutput());

        $this->assertSame(['v1.0.0'], $this->remoteTags());
    }

    public function testGlobalTagPrefixIsApplied()
    {
        $output = $this->runSplit(
            ['remote-pattern' => 'file://' . $this->remoteDir],
            ['remote-tag-prefix' => 'release-']
        );

        $this->assertStringContainsString('Pushing tag release-1.0.0', $output);
        $this->assertSame(['release-1.0.0'], $this->remoteTags());
    }

    public function testLocalTagPrefixOverridesGlobal()
    {
        $output = $this->runSplit(
            ['remote-pattern' => 'file://' . $this->remoteDir, 'remote-tag-prefix' => ''],
            ['remote-tag-prefix' => 'release-']
        );

        $this->assertStringContainsString('Pushing tag 1.0.0', $output);
        $this->assertSame(['1.0.0'], $this->remoteTags());
    }

    /**
     * Copies the fixture into a git repo, configures `uni-split` for demo/logger
     * (and optionally the root composer.json), runs `uni:split` and returns its output.
     */
    private function runSplit(array $loggerSplitConfig, ?array $rootSplitConfig = null): string
    {
        // 1. Copy fixture to temp dir
        $process = new Process(['cp', '-r', $this->fixtureDir, $this->tempDir . '/fixture']);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Failed to copy fixture');
        $workDir = $this->tempDir . '/fixture';
        if (file_exists($workDir . '/.git')) {
            unlink($workDir . '/.git');
        }

        // 2. Setup bare remote
        $process = new Process(['git', 'init', '--bare'], $this->remoteDir);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Failed to init bare remote');

        // 3. Configure split
        $this->setSplitConfig($workDir . '/packages/logger/composer.json', $loggerSplitConfig);
        if ($rootSplitConfig !== null) {
            $this->setSplitConfig($workDir . '/composer.json', $rootSplitConfig);
        }

        // 4. Init git and commit
        $commands = [
            ['git', 'init'],
            ['git', 'config', 'user.email', 'test@example.com'],
            ['git', 'config', 'user.name', 'Test User'],
            ['git', 'add', '.'],
            ['git', 'commit', '-m', 'Initial commit'],
        ];
        foreach ($commands as $cmd) {
            $process = new Process($cmd, $workDir);
            $process->run();
            $this->assertTrue($process->isSuccessful(), 'Failed git setup: ' . $process->getErrorOutput());
        }

        // 5. Run composer uni:split
        $process = new Process(['composer', 'uni:split', '-v'], $workDir);
        $process->setEnv(['COMPOSER_HOME' => $this->composerHome]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'SplitCommand failed: ' . $process->getErrorOutput());

        return $process->getOutput() . $process->getErrorOutput();
    }

    private function setSplitConfig(string $composerFile, array $splitConfig): void
    {
        $json = json_decode(file_get_contents($composerFile), true);
        $json['extra']['uni-split'] = $splitConfig;
        file_put_contents($composerFile, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function remoteTags(): array
    {
        $process = new Process(['git', 'tag'], $this->remoteDir);
        $process->run();

        return array_values(array_filter(explode("\n", trim($process->getOutput()))));
    }
}
