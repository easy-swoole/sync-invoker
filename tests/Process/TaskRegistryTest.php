<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;
use Swoole\Table;

final class TaskRegistryTest extends TestCase
{
    public function testScanOnlyReportsActiveExpiredTasksAndRechecksTheirIds(): void
    {
        $tasks = new TaskRegistry(3);
        $first = $tasks->nextId();
        $second = $tasks->nextId();
        self::assertTrue($tasks->start(0, $first, new Deadline(2.0)));
        self::assertTrue($tasks->start(1, $second, new Deadline(3.0)));
        self::assertFalse($tasks->start(0, $second, new Deadline(1.0)));
        self::assertSame([], iterator_to_array($tasks->expired(1_999_999_999)));
        $expired = iterator_to_array($tasks->expired(2_000_000_000));
        self::assertSame([0 => $first], $expired);
        self::assertSame([0 => $first, 1 => $second], iterator_to_array($tasks->expired(3_000_000_000)));

        self::assertTrue($tasks->finish(0, $first));
        $tasks->reset(1);
        self::assertSame([], iterator_to_array($tasks->expired(PHP_INT_MAX)));
        self::assertTrue($tasks->start(0, $tasks->nextId(), new Deadline(4.0)));
        self::assertSame([], iterator_to_array($tasks->expired(3_000_000_000)));

        $table = new Table(256);
        $table->column('pId', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['pId' => getmypid() + 1]);
        self::assertNull($tasks->claimTimeout(0, $expired[0], $table));
    }

    public function testFailedSignalOnlyReleasesItsOwnClaim(): void
    {
        $table = new Table(256);
        $table->column('pId', Table::TYPE_INT, 8);
        $table->create();
        $table->set('0', ['pId' => getmypid() + 1]);
        $tasks = new TaskRegistry(1);
        $first = $tasks->nextId();
        $tasks->start(0, $first, Deadline::after(1.0));
        self::assertNotNull($tasks->claimTimeout(0, $first, $table));
        $tasks->cancelTermination(0, $first);
        self::assertTrue($tasks->finish(0, $first));

        $second = $tasks->nextId();
        $tasks->start(0, $second, Deadline::after(1.0));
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

        self::assertTrue($tasks->start(0, $first, Deadline::after(1.0)));
        self::assertNull($tasks->claimTimeout(0, $second, $workers));
        self::assertTrue($tasks->finish(0, $first));
        self::assertTrue($tasks->start(0, $second, Deadline::after(1.0)));
        self::assertNull($tasks->claimTimeout(0, $first, $workers));
        self::assertSame(1001, $tasks->claimTimeout(0, $second, $workers));
        self::assertFalse($tasks->finish(0, $second));
        self::assertTrue($tasks->isTerminating(0));

        $tasks->reset(0);
        $workers->set('0', ['pId' => 1002]);
        $third = $tasks->nextId();
        self::assertGreaterThan($second, $third);
        self::assertTrue($tasks->start(0, $third, Deadline::after(1.0)));
        self::assertNull($tasks->claimTimeout(0, $second, $workers));
        self::assertTrue($tasks->finish(0, $third));
    }
}
