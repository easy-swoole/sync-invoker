<?php

namespace EasySwoole\SyncInvoker\Process;

use Swoole\Atomic\Long;
use Swoole\Table;

/** One shared counter and one reusable slot per worker. No per-request history. */
final class TaskRegistry
{
    private const IDLE = 0;

    private Long $sequence;
    /** @var array<int, Long> Zero is idle, a positive ID is running, and its negative reserves termination. */
    private array $running = [];

    public function __construct(int $workerNum)
    {
        $this->sequence = new Long();
        for ($i = 0; $i < $workerNum; ++$i) {
            $this->running[$i] = new Long(self::IDLE);
        }
    }

    public function nextId(): int
    {
        return $this->sequence->add(1);
    }

    public function reset(int $workerId): void
    {
        $this->running[$workerId]->set(self::IDLE);
    }

    public function start(int $workerId, int $taskId): bool
    {
        return $taskId > 0 && $this->running[$workerId]->cmpset(self::IDLE, $taskId);
    }

    public function finish(int $workerId, int $taskId): bool
    {
        return $this->running[$workerId]->cmpset($taskId, self::IDLE);
    }

    public function isTerminating(int $workerId): bool
    {
        return $this->running[$workerId]->get() < 0;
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
