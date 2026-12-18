<?php

namespace SteadyUa\Unicorn\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SteadyUa\Unicorn\MonorepoLock;

/**
 * flock() locks belong to an open file, so two instances conflict even in one process.
 */
class MonorepoLockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unicorn_lock_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink((new MonorepoLock($this->dir))->getFile());
        rmdir($this->dir);
    }

    public function testSecondLockFailsUntilReleased(): void
    {
        $first = new MonorepoLock($this->dir);
        $second = new MonorepoLock($this->dir);

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());
        $this->assertTrue($second->isLocked());

        $first->release();

        $this->assertFalse($second->isLocked());
        $this->assertTrue($second->acquire());
        $second->release();
    }

    public function testSamePathGivesSameLock(): void
    {
        $this->assertSame(
            (new MonorepoLock($this->dir))->getFile(),
            (new MonorepoLock($this->dir . '/../' . basename($this->dir)))->getFile()
        );
    }

    public function testOtherMonorepoIsNotLocked(): void
    {
        $lock = new MonorepoLock($this->dir);
        $this->assertTrue($lock->acquire());

        $this->assertFalse((new MonorepoLock(sys_get_temp_dir()))->isLocked());
        $lock->release();
    }
}
