<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Swoole\Table;

final class TaskRegistryTest extends TestCase
{
    public function testFailedSignalOnlyReleasesItsOwnClaim(): void
    {
        $table = new Table(256);
        $table->column('pId', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['pId' => getmypid() + 1]);
        $tasks = new TaskRegistry(1);
        $first = $tasks->nextId();
        $tasks->start(0, $first);
        self::assertNotNull($tasks->claimTimeout(0, $first, $table));
        $tasks->cancelTermination(0, $first);
        self::assertTrue($tasks->finish(0, $first));

        $second = $tasks->nextId();
        $tasks->start(0, $second);
        self::assertNotNull($tasks->claimTimeout(0, $second, $table));
        $tasks->cancelTermination(0, $first);
        self::assertTrue($tasks->isTerminating(0));
    }

    public function testLateTimeoutCannotClaimNextTaskOrReplacementWorker(): void
    {
        $workers = new Table(256);
        $workers->column('pId', Table::TYPE_INT, 8);
        $workers->create();
        $workers->set('0', ['pId' => 1001]);
        $tasks = new TaskRegistry(1);
        $first = $tasks->nextId();
        $second = $tasks->nextId();

        self::assertTrue($tasks->start(0, $first));
        self::assertNull($tasks->claimTimeout(0, $second, $workers));
        self::assertTrue($tasks->finish(0, $first));
        self::assertTrue($tasks->start(0, $second));
        self::assertNull($tasks->claimTimeout(0, $first, $workers));
        self::assertSame(1001, $tasks->claimTimeout(0, $second, $workers));
        self::assertFalse($tasks->finish(0, $second));
        self::assertTrue($tasks->isTerminating(0));

        $tasks->reset(0);
        $workers->set('0', ['pId' => 1002]);
        $third = $tasks->nextId();
        self::assertGreaterThan($second, $third);
        self::assertTrue($tasks->start(0, $third));
        self::assertNull($tasks->claimTimeout(0, $second, $workers));
        self::assertTrue($tasks->finish(0, $third));
    }
}
