<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use Composer\Composer;
use Composer\Factory;
use Composer\IO\NullIO;
use Composer\Policy\PolicyConfig;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use PHPUnit\Framework\TestCase;
use SteadyUa\Unicorn\Provider;

class RootPolicyTest extends TestCase
{
    private string $dir;
    private string $cwd;
    /** @var string|false */
    private $composerHome;

    protected function setUp(): void
    {
        if (!class_exists(PolicyConfig::class)) {
            $this->markTestSkipped('Composer 2.10+ is required');
        }
        $this->dir = realpath(sys_get_temp_dir()) . '/unicorn_policy_' . uniqid();
        mkdir($this->dir . '/home', 0777, true);
        mkdir($this->dir . '/pkg');
        $this->cwd = getcwd();
        $this->composerHome = Platform::getEnv('COMPOSER_HOME');
        Platform::putEnv('COMPOSER_HOME', $this->dir . '/home');
        chdir($this->dir . '/pkg');
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        chdir($this->cwd);
        $this->composerHome === false
            ? Platform::clearEnv('COMPOSER_HOME')
            : Platform::putEnv('COMPOSER_HOME', $this->composerHome);
        (new Filesystem())->removeDirectory($this->dir);
    }

    public function testRootPolicyReplacesPackagePolicyAndKeepsGlobal(): void
    {
        $this->write('home/config.json', ['policy' => ['advisories' => ['ignore-id' => ['GLOBAL']]]]);
        [$composer, $provider] = $this->create(
            ['policy' => ['advisories' => ['ignore-id' => ['ROOT']]]],
            ['policy' => ['advisories' => ['block' => false, 'ignore-id' => ['PACKAGE']]]]
        );

        $provider->applyRootPolicy();

        foreach ([$composer, $provider->uniComposer(new NullIO())] as $instance) {
            $advisories = PolicyConfig::fromConfig($instance->getConfig())->advisories;
            $this->assertTrue($advisories->block);
            $this->assertSame(['GLOBAL', 'ROOT'], array_keys($advisories->getIgnoreIdForOperation('block')));
        }
    }

    public function testDisabledRootPolicy(): void
    {
        [$composer, $provider] = $this->create(['policy' => false], ['policy' => ['advisories' => true]]);

        $provider->applyRootPolicy();

        $this->assertFalse(PolicyConfig::fromConfig($composer->getConfig())->enabled);
    }

    public function testEnabledRootPolicyOverridesDisabledPackagePolicy(): void
    {
        [$composer, $provider] = $this->create(['policy' => true], ['policy' => false]);

        $provider->applyRootPolicy();

        $this->assertTrue(PolicyConfig::fromConfig($composer->getConfig())->advisories->block);
    }

    public function testPackagePolicyIsKeptWithoutRootPolicy(): void
    {
        [$composer, $provider] = $this->create([], ['policy' => ['advisories' => ['block' => false]]]);

        $provider->applyRootPolicy();

        $this->assertFalse(PolicyConfig::fromConfig($composer->getConfig())->advisories->block);
    }

    public function testLegacyAuditSectionIsInherited(): void
    {
        [$composer, $provider] = $this->create(['audit' => ['ignore' => ['ROOT']]], []);

        $provider->applyRootPolicy();

        foreach ([$composer, $provider->uniComposer(new NullIO())] as $instance) {
            $advisories = PolicyConfig::fromConfig($instance->getConfig())->advisories;
            $this->assertArrayHasKey('ROOT', $advisories->getIgnoreListForOperation('block'));
        }
    }

    /** @dataProvider trustedPolicies */
    public function testMonorepoLockIsTrusted(array $rootConfig, bool $malwareBlock): void
    {
        [$composer, $provider] = $this->create($rootConfig, []);

        $provider->applyRootPolicy();
        $provider->trustMonorepoLock();

        $policy = PolicyConfig::fromConfig($composer->getConfig());
        $this->assertFalse($policy->advisories->block);
        $this->assertSame($malwareBlock, $policy->malware->block);
    }

    public static function trustedPolicies(): array
    {
        return [
            'default' => [[], true],
            'enabled' => [['policy' => true], true],
            'disabled' => [['policy' => false], false],
            'advisories enabled' => [['policy' => ['advisories' => true]], true],
            'advisories disabled' => [['policy' => ['advisories' => false]], true],
            'malware disabled' => [['policy' => ['malware' => false]], false],
            'legacy audit' => [['audit' => ['block-insecure' => true]], true],
        ];
    }

    public function testTrustedLockKeepsAuditSettingsAndMonorepoPolicy(): void
    {
        [$composer, $provider] = $this->create(['policy' => ['advisories' => ['ignore-id' => ['ROOT']]]], []);

        $provider->applyRootPolicy();
        $provider->trustMonorepoLock();

        $advisories = PolicyConfig::fromConfig($composer->getConfig())->advisories;
        $this->assertArrayHasKey('ROOT', $advisories->getIgnoreIdForOperation('audit'));
        $uniConfig = $provider->uniComposer(new NullIO())->getConfig();
        $this->assertTrue(PolicyConfig::fromConfig($uniConfig)->advisories->block);
    }

    /** @return array{Composer, Provider} */
    private function create(array $rootConfig, array $packageConfig): array
    {
        $this->write('composer.json', $rootConfig, [
            'type' => 'monorepo',
            'repositories' => [['type' => 'path', 'url' => './pkg']],
        ]);
        $this->write('pkg/composer.json', $packageConfig, ['name' => 'demo/pkg', 'version' => '1.0.0']);
        $composer = (new Factory())->createComposer(new NullIO(), $this->dir . '/pkg/composer.json', true);

        return [$composer, new Provider($this->dir . '/pkg', $composer)];
    }

    private function write(string $file, array $config, array $json = []): void
    {
        if ($config) {
            $json['config'] = $config;
        }
        file_put_contents($this->dir . '/' . $file, json_encode($json));
    }
}
