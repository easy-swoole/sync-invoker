<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Atomic\Long;
use Swoole\Table;

/** Shared worker status and one reusable watchdog slot per worker. */
final class WorkerRegistry
{
    public const CAPACITY = 256;
    private const IDLE = 0;

    /** @var list<WorkerSlot> */
    private array $slots = [];
    /** @var array<int, Long> Worker-local sequences survive child restarts. */
    private array $sequences = [];
    /** @var array<int, Long> Zero is idle, a positive ID is running, and its negative reserves termination. */
    private array $running = [];
    /** @var array<int, Long> Absolute monotonic time in nanoseconds. */
    private array $deadlines = [];

    /** @param list<string> $socketPaths */
    public function __construct(private Table $table, array $socketPaths)
    {
        if (!$socketPaths || count($socketPaths) > self::CAPACITY) {
            throw new \InvalidArgumentException('Worker count must be between 1 and ' . self::CAPACITY);
        }
        foreach ($socketPaths as $path) {
            $this->slots[] = new WorkerSlot($path);
            $this->sequences[] = new Long();
            $this->running[] = new Long(self::IDLE);
            $this->deadlines[] = new Long(0);
        }
    }

    /** @return list<WorkerSlot> */
    public function slots(): array
    {
        return $this->slots;
    }

    public static function createTable(): Table
    {
        // Numeric keys can exhaust Swoole's default collision buffer before all 256 slots are registered.
        $table = new Table(self::CAPACITY, 1.0);
        $table->column('isAvailable', Table::TYPE_INT, 1);
        $table->column('pId', Table::TYPE_INT, 8);
        $table->create();
        return $table;
    }

    public function slot(int $workerId): WorkerSlot
    {
        return $this->slots[$workerId];
    }

    public function reclaimReservations(int $nowNanos): void
    {
        foreach ($this->slots as $slot) {
            $slot->reclaim($nowNanos);
        }
    }

    public function register(int $workerId, int $pid): void
    {
        if (!$this->table->set((string) $workerId, ['isAvailable' => 1, 'pId' => $pid])) {
            throw new \RuntimeException("Could not register worker {$workerId}");
        }
        $this->slots[$workerId]->ready();
    }

    public function unregister(int $workerId): void
    {
        $this->slots[$workerId]->offline();
        $this->table->del((string) $workerId);
        $this->running[$workerId]->set(self::IDLE);
        $this->deadlines[$workerId]->set(0);
    }

    public function start(int $workerId, Deadline $deadline): int
    {
        $slot = $this->running[$workerId];
        if ($slot->get() !== self::IDLE) {
            throw new \LogicException("Worker {$workerId} already has a running task");
        }

        // Only this worker publishes tasks. Watchdog checks both worker index and sequence.
        $taskId = $this->sequences[$workerId]->add(1);
        $this->deadlines[$workerId]->set($deadline->nanoseconds());
        $slot->set($taskId);
        return $taskId;
    }

    public function finish(int $workerId, int $taskId): bool
    {
        if (!$this->running[$workerId]->cmpset($taskId, self::IDLE)) {
            return false;
        }
        $this->deadlines[$workerId]->set(0);
        return true;
    }

    /** @return \Generator<int, int> Worker index => task ID, revalidated by claimTimeout(). */
    public function expired(int $nowNanos): \Generator
    {
        foreach ($this->running as $workerId => $slot) {
            $taskId = $slot->get();
            if ($taskId > 0) {
                $deadline = $this->deadlines[$workerId]->get();
                if ($deadline > 0 && $deadline <= $nowNanos) {
                    yield $workerId => $taskId;
                }
            }
        }
    }

    public function isTerminating(int $workerId): bool
    {
        return $this->running[$workerId]->get() < 0;
    }

    /** Called once by the new watchdog if its predecessor exited between claiming and signalling. */
    public function retryInterruptedClaims(): void
    {
        foreach ($this->running as $workerId => $slot) {
            $id = $slot->get();
            if ($id < 0) {
                $this->cancelTermination($workerId, -$id);
            }
        }
    }

    public function cancelTermination(int $workerId, int $taskId): void
    {
        $this->running[$workerId]->cmpset(-$taskId, $taskId);
    }

    public function claimTimeout(int $workerId, int $taskId): ?int
    {
        $slot = $this->running[$workerId];
        if ($taskId <= 0 || $slot->get() !== $taskId) {
            return null;
        }

        // Read the PID before claiming. A replacement resets the slot before publishing its PID.
        $pid = (int) $this->table->get((string) $workerId, 'pId');
        if ($pid <= 1 || $pid === getmypid() || !$slot->cmpset($taskId, -$taskId)) {
            return null;
        }
        return $pid;
    }
}
