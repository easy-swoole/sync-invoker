<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;

final class WorkerRegistryTest extends TestCase
{
    private WorkerRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new WorkerRegistry(['one.sock', 'two.sock']);
        $this->registry->slot(0)->register(getmypid() + 1);
        $this->registry->slot(1)->register(getmypid() + 2);
    }

    public function testAcquireSkipsReservedAndOfflineSlots(): void
    {
        $deadline = Deadline::after(3);
        [$first, $second] = $this->registry->slots();
        $first->unregister();
        [$selected, $token] = $this->registry->tryAcquire($deadline);
        self::assertSame($second, $selected);
        self::assertNull($this->registry->tryAcquire($deadline));
        self::assertSame([['isAvailable' => 0, 'pId' => getmypid() + 2]], $this->registry->workerInfo());
        self::assertTrue($second->cancel($token));
        self::assertSame([['isAvailable' => 1, 'pId' => getmypid() + 2]], $this->registry->workerInfo());
    }

    public function testSocketPathAndReservationBelongToTheSameSlot(): void
    {
        [$first, $second] = $this->registry->slots();
        self::assertSame('one.sock', $first->socketPath);
        self::assertSame('two.sock', $second->socketPath);
        self::assertNotNull($second->reserve(Deadline::after(1)));
        self::assertTrue($this->registry->slot(0)->isIdle());
        self::assertFalse($this->registry->slot(1)->isIdle());
    }

    public function testEmptyRegistryCannotBeUsedForDispatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WorkerRegistry([]);
    }

    public function testCallerCleanupClearsWatchedTaskAndIgnoresOldPidAfterRestart(): void
    {
        $slot = $this->registry->slot(0);
        $worker = new Worker(new Config(), 0, $slot);
        $pid = $slot->pid();
        $task = $slot->startTask(Deadline::after(1));
        $worker->cleanupAfterExit($pid);
        self::assertSame(0, $slot->pid());
        self::assertFalse($slot->isIdle());
        self::assertFalse($slot->finishTask($task));

        $slot->register($pid + 10);
        $token = $slot->reserve(Deadline::after(1));
        $worker->cleanupAfterExit($pid);
        self::assertSame($pid + 10, $slot->pid());
        self::assertTrue($slot->accept($token));
    }

    public function testIndependentDeadlinesAndWorkerLocalSequences(): void
    {
        [$a, $b] = $this->registry->slots();
        $first = $a->startTask(new Deadline(2.0));
        $second = $b->startTask(new Deadline(3.0));
        self::assertSame(1, $first);
        self::assertSame(1, $second);
        self::assertNull($a->claimExpiredTask(1_999_999_999));
        self::assertSame(['pid' => $a->pid(), 'taskId' => $first], $a->claimExpiredTask(2_000_000_000));
        self::assertNull($a->claimExpiredTask(PHP_INT_MAX));
        $a->cancelTermination($first);
        self::assertNull($b->claimExpiredTask(2_000_000_000));
        self::assertSame(['pid' => $b->pid(), 'taskId' => $second], $b->claimExpiredTask(3_000_000_000));
        self::assertTrue($a->finishTask($first));
        $b->unregister();
        self::assertNull($a->claimExpiredTask(PHP_INT_MAX));
        self::assertNull($b->claimExpiredTask(PHP_INT_MAX));
    }

    public function testCannotOverwriteAnActiveTask(): void
    {
        $slot = $this->registry->slot(0);
        $slot->startTask(Deadline::after(1.0));
        $this->expectException(\LogicException::class);
        $slot->startTask(Deadline::after(1.0));
    }

    public function testLateClaimCannotTargetNextTaskOrReplacementProcess(): void
    {
        $slot = $this->registry->slot(0);
        $first = $slot->startTask(new Deadline(1.0));
        self::assertTrue($slot->finishTask($first));
        $second = $slot->startTask(new Deadline(2.0));
        self::assertNull($slot->claimExpiredTask(1_000_000_000));
        self::assertSame(['pid' => getmypid() + 1, 'taskId' => $second], $slot->claimExpiredTask(2_000_000_000));
        self::assertFalse($slot->finishTask($second));
        self::assertTrue($slot->isTerminating());

        $slot->unregister();
        self::assertFalse($slot->isTerminating());
        $slot->register(getmypid() + 3);
        $third = $slot->startTask(new Deadline(3.0));
        self::assertGreaterThan($second, $third);
        self::assertNull($slot->claimExpiredTask(2_000_000_000));
        self::assertFalse($slot->finishTask($second));
        self::assertFalse($slot->finishTask($first));
        self::assertTrue($slot->finishTask($third));
    }

    public function testFailedSignalOnlyReleasesItsOwnClaim(): void
    {
        $slot = $this->registry->slot(0);
        $first = $slot->startTask(new Deadline(1.0));
        self::assertSame($first, $slot->claimExpiredTask(PHP_INT_MAX)['taskId']);
        $slot->cancelTermination($first);
        self::assertTrue($slot->finishTask($first));

        $second = $slot->startTask(new Deadline(2.0));
        self::assertSame($second, $slot->claimExpiredTask(PHP_INT_MAX)['taskId']);
        $slot->cancelTermination($first);
        self::assertTrue($slot->isTerminating());
    }
}
