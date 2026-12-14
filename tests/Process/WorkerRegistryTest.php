<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;
use Swoole\Table;

final class WorkerRegistryTest extends TestCase
{
    private Table $table;
    private WorkerRegistry $registry;

    protected function setUp(): void
    {
        $this->table = WorkerRegistry::createTable();
        $this->registry = new WorkerRegistry($this->table, ['one.sock', 'two.sock']);
        $this->registry->register(0, getmypid() + 1);
        $this->registry->register(1, getmypid() + 2);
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
        $registry = new WorkerRegistry($this->table, $paths);
        for ($id = 0; $id < WorkerRegistry::CAPACITY; ++$id) {
            $registry->register($id, 1000 + $id);
        }
        self::assertSame(WorkerRegistry::CAPACITY, $this->table->count());
        self::assertSame(1255, $this->table->get('255', 'pId'));
    }

    public function testScanRespectsIndependentDeadlinesAndWorkerLocalSequences(): void
    {
        $first = $this->registry->start(0, new Deadline(2.0));
        $second = $this->registry->start(1, new Deadline(3.0));
        self::assertSame(1, $first);
        self::assertSame(1, $second);
        self::assertSame([], iterator_to_array($this->registry->expired(1_999_999_999)));
        self::assertSame([0 => $first], iterator_to_array($this->registry->expired(2_000_000_000)));
        self::assertSame([0 => $first, 1 => $second], iterator_to_array($this->registry->expired(3_000_000_000)));
        self::assertTrue($this->registry->finish(0, $first));
        $this->registry->unregister(1);
        self::assertSame([], iterator_to_array($this->registry->expired(PHP_INT_MAX)));
    }

    public function testCannotOverwriteAnActiveTask(): void
    {
        $this->registry->start(0, Deadline::after(1.0));
        $this->expectException(\LogicException::class);
        $this->registry->start(0, Deadline::after(1.0));
    }

    public function testLateClaimCannotTargetNextTaskOrReplacementProcess(): void
    {
        $first = $this->registry->start(0, new Deadline(1.0));
        self::assertTrue($this->registry->finish(0, $first));
        $second = $this->registry->start(0, new Deadline(2.0));
        self::assertNull($this->registry->claimTimeout(0, $first));
        self::assertSame(getmypid() + 1, $this->registry->claimTimeout(0, $second));
        self::assertFalse($this->registry->finish(0, $second));
        self::assertTrue($this->registry->isTerminating(0));

        $this->registry->unregister(0);
        self::assertFalse($this->registry->isTerminating(0));
        $this->registry->register(0, getmypid() + 3);
        $third = $this->registry->start(0, new Deadline(3.0));
        self::assertGreaterThan($second, $third);
        self::assertNull($this->registry->claimTimeout(0, $second));
        self::assertNull($this->registry->claimTimeout(0, $first));
        self::assertTrue($this->registry->finish(0, $third));
    }

    public function testFailedSignalOnlyReleasesItsOwnClaim(): void
    {
        $first = $this->registry->start(0, new Deadline(1.0));
        self::assertNotNull($this->registry->claimTimeout(0, $first));
        $this->registry->cancelTermination(0, $first);
        self::assertTrue($this->registry->finish(0, $first));

        $second = $this->registry->start(0, new Deadline(2.0));
        self::assertNotNull($this->registry->claimTimeout(0, $second));
        $this->registry->cancelTermination(0, $first);
        self::assertTrue($this->registry->isTerminating(0));
    }
}
