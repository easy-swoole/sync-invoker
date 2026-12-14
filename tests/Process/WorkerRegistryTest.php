<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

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

    public function testEveryWorkerCanRegisterAtCapacity(): void
    {
        $paths = array_map(static fn (int $i) => "worker-{$i}.sock", range(0, WorkerRegistry::CAPACITY - 1));
        $registry = new WorkerRegistry($paths);
        for ($id = 0; $id < WorkerRegistry::CAPACITY; ++$id) {
            $registry->slot($id)->register(1000 + $id);
        }
        self::assertCount(WorkerRegistry::CAPACITY, $registry->workerInfo());
        self::assertSame(1255, $registry->slot(255)->pid());
    }

    public function testIndependentDeadlinesAndWorkerLocalSequences(): void
    {
        [$a, $b] = $this->registry->slots();
        $first = $a->startTask(new Deadline(2.0));
        $second = $b->startTask(new Deadline(3.0));
        self::assertSame(1, $first);
        self::assertSame(1, $second);
        self::assertNull($a->expiredTask(1_999_999_999));
        self::assertSame($first, $a->expiredTask(2_000_000_000));
        self::assertNull($b->expiredTask(2_000_000_000));
        self::assertSame($second, $b->expiredTask(3_000_000_000));
        self::assertTrue($a->finishTask($first));
        $b->unregister();
        self::assertNull($a->expiredTask(PHP_INT_MAX));
        self::assertNull($b->expiredTask(PHP_INT_MAX));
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
        self::assertNull($slot->claimTimeout($first));
        self::assertSame(getmypid() + 1, $slot->claimTimeout($second));
        self::assertFalse($slot->finishTask($second));
        self::assertTrue($slot->isTerminating());

        $slot->unregister();
        self::assertFalse($slot->isTerminating());
        $slot->register(getmypid() + 3);
        $third = $slot->startTask(new Deadline(3.0));
        self::assertGreaterThan($second, $third);
        self::assertNull($slot->claimTimeout($second));
        self::assertNull($slot->claimTimeout($first));
        self::assertTrue($slot->finishTask($third));
    }

    public function testFailedSignalOnlyReleasesItsOwnClaim(): void
    {
        $slot = $this->registry->slot(0);
        $first = $slot->startTask(new Deadline(1.0));
        self::assertNotNull($slot->claimTimeout($first));
        $slot->cancelTermination($first);
        self::assertTrue($slot->finishTask($first));

        $second = $slot->startTask(new Deadline(2.0));
        self::assertNotNull($slot->claimTimeout($second));
        $slot->cancelTermination($first);
        self::assertTrue($slot->isTerminating());
    }
}
