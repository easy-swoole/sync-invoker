<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Process\WorkerPool;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;
use Swoole\Table;

final class WorkerPoolTest extends TestCase
{
    private Table $table;
    private WorkerPool $pool;

    protected function setUp(): void
    {
        $this->table = WorkerPool::createTable();
        $this->pool = new WorkerPool($this->table);
        $this->pool->register(0, 1001);
        $this->pool->register(1, 1002);
        $this->pool->setAvailable(1, false);
    }

    public function testEveryConfiguredWorkerCanRegisterAtCapacity(): void
    {
        for ($id = 0; $id < WorkerPool::CAPACITY; ++$id) {
            $this->pool->register($id, 1000 + $id);
        }
        self::assertSame(WorkerPool::CAPACITY, $this->table->count());
        self::assertSame(1255, $this->table->get('255', 'pId'));
    }

    public function testPrefersIdleWorkerWithoutChangingItsState(): void
    {
        self::assertSame(0, $this->pool->select([0, 1]));
        self::assertSame(1, $this->table->get('0', 'isAvailable'));
        self::assertSame(0, $this->table->get('1', 'isAvailable'));
    }

    public function testSelectsBusyWorkerWhenAllAreBusy(): void
    {
        $this->table->set('0', ['isAvailable' => 0]);

        self::assertContains($this->pool->select([0, 1]), [0, 1]);
        self::assertSame(0, $this->table->get('0', 'isAvailable'));
        self::assertSame(0, $this->table->get('1', 'isAvailable'));
    }

    public function testSkipsTerminatingWorkerUntilItIsReplaced(): void
    {
        $tasks = new TaskRegistry(2);
        $pool = new WorkerPool($this->table, $tasks);
        $id = $tasks->nextId();
        self::assertTrue($tasks->start(0, $id, Deadline::after(1.0)));
        $pool->register(0, getmypid() + 1);
        self::assertNotNull($tasks->claimTimeout(0, $id, $this->table));
        self::assertSame(1, $pool->select([0, 1]));
        self::assertNull($pool->select([0]));

        $pool->unregister(0);
        self::assertFalse($tasks->isTerminating(0));
        $pool->register(0, getmypid() + 2);
        self::assertSame(0, $pool->select([0, 1]));
    }

    public function testSkipsWorkersWithoutPid(): void
    {
        $this->table->set('0', ['pId' => 0]);
        self::assertSame(1, $this->pool->select([0, 1]));

        $this->table->del('1');
        self::assertNull($this->pool->select([0, 1]));
    }
}
