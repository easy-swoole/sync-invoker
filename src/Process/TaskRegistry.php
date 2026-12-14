<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Atomic\Long;
use Swoole\Table;

/** One shared counter and one reusable slot per worker. No per-request history. */
final class TaskRegistry
{
    private const IDLE = 0;

    private Long $sequence;
    /** @var array<int, Long> Zero is idle, a positive ID is running, and its negative reserves termination. */
    private array $running = [];
    /** @var array<int, Long> Absolute monotonic time in nanoseconds. */
    private array $deadlines = [];

    public function __construct(int $workerNum)
    {
        $this->sequence = new Long();
        for ($i = 0; $i < $workerNum; ++$i) {
            $this->running[$i] = new Long(self::IDLE);
            $this->deadlines[$i] = new Long(0);
        }
    }

    public function nextId(): int
    {
        return $this->sequence->add(1);
    }

    public function reset(int $workerId): void
    {
        $this->running[$workerId]->set(self::IDLE);
        $this->deadlines[$workerId]->set(0);
    }

    public function start(int $workerId, int $taskId, Deadline $deadline): bool
    {
        $slot = $this->running[$workerId];
        if ($taskId <= 0 || $slot->get() !== self::IDLE) {
            return false;
        }

        // Only the synchronous worker publishes tasks. Publish the ID last.
        $this->deadlines[$workerId]->set($deadline->nanoseconds());
        return $slot->cmpset(self::IDLE, $taskId);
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

    public function claimTimeout(int $workerId, int $taskId, Table $workers): ?int
    {
        $slot = $this->running[$workerId];
        if ($taskId <= 0 || $slot->get() !== $taskId) {
            return null;
        }

        // Read the PID before claiming. A replacement resets the slot before publishing its PID.
        $pid = (int) $workers->get((string) $workerId, 'pId');
        if ($pid <= 1 || $pid === getmypid() || !$slot->cmpset($taskId, -$taskId)) {
            return null;
        }
        return $pid;
    }
}
