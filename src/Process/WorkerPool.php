<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Coroutine;
use Swoole\Process;
use Swoole\Table;

final class WorkerPool
{
    public const CAPACITY = 256;

    public function __construct(private Table $table, private ?TaskRegistry $tasks = null)
    {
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

    public function register(int $workerId, int $pid): void
    {
        if (!$this->table->set((string) $workerId, ['isAvailable' => 1, 'pId' => $pid])) {
            throw new \RuntimeException("Could not register worker {$workerId}");
        }
    }

    public function unregister(int $workerId): void
    {
        $this->table->del((string) $workerId);
        $this->tasks?->reset($workerId);
    }

    public function setAvailable(int $workerId, bool $available): void
    {
        $this->table->set((string) $workerId, ['isAvailable' => (int) $available]);
    }

    /** @param array<int, string> $sockets */
    public function waitForWorker(array $sockets, Deadline $deadline): ?int
    {
        $ids = array_keys($sockets);
        while (!$deadline->isExpired()) {
            $worker = $this->select($ids);
            if ($worker !== null) {
                return $worker;
            }
            if (Coroutine::getCid() >= 0) {
                Coroutine::sleep(0.001);
            } else {
                usleep(1000);
            }
        }
        return null;
    }

    /** @param list<int> $ids */
    public function select(array $ids): ?int
    {
        $idle = [];
        $busy = [];
        foreach ($ids as $id) {
            $worker = $this->table->get((string) $id);
            if ($worker === false || $worker['pId'] <= 0 || $this->tasks?->isTerminating($id)) {
                continue;
            }
            if ($worker['isAvailable'] === 1) {
                $idle[] = $id;
            } else {
                $busy[] = $id;
            }
        }
        $candidates = $idle ?: $busy;
        return $candidates === [] ? null : $candidates[array_rand($candidates)];
    }

    public function terminateIfRunning(int $workerId, int $taskId): bool
    {
        $pid = $this->tasks?->claimTimeout($workerId, $taskId, $this->table);
        if ($pid === null) {
            return false;
        }

        $sent = false;
        try {
            $sent = Process::kill($pid, SIGKILL);
            return $sent;
        } finally {
            if (!$sent) {
                $this->tasks->cancelTermination($workerId, $taskId);
            }
        }
    }
}
