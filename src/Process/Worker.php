<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\PacketReader;
use Swoole\Coroutine\Socket;
use Swoole\Process;
use Swoole\Timer;

class Worker extends AbstractUnixProcess
{
    private Config $config;
    private WorkerPool $pool;
    private ?TaskRegistry $tasks;
    private int $workerIndex;
    private int $executed = 0;
    private bool $retiring = false;
    private bool $registered = false;

    public function run(mixed $arg): void
    {
        $this->config = $arg['config'];
        $this->workerIndex = $arg['workerIndex'];
        $this->tasks = $arg['tasks'] ?? null;
        $this->pool = new WorkerPool($arg['workerTable'], $this->tasks);
        // SIGKILL bypasses cleanup, so also clear the previous worker's slot on startup.
        $this->pool->unregister($this->workerIndex);
        $onStart = $this->config->getOnWorkerStart();
        if ($onStart !== null) {
            $onStart($this);
        }

        // The parent publishes socketServer only after bind() and listen() succeed.
        $timer = Timer::tick(1, function (int $timerId): void {
            if (isset($this->socketServer)) {
                Timer::clear($timerId);
                $this->registerOnce();
            }
        });
        if ($timer === false) {
            throw new \RuntimeException('Could not schedule worker registration');
        }
        try {
            parent::run($arg);
        } finally {
            if (Timer::exists($timer)) {
                Timer::clear($timer);
            }
            $this->pool->unregister($this->workerIndex);
        }
    }

    protected function onShutDown(): void
    {
        // Startup may fail before the parent initializes the listening socket.
        if (isset($this->socketServer)) {
            parent::onShutDown();
        } else {
            $this->isShutDown = true;
        }
    }

    private function registerOnce(): void
    {
        if (!$this->registered && !$this->isShutDown) {
            $this->pool->register($this->workerIndex, $this->getPid() ?: getmypid());
            $this->registered = true;
        }
    }

    public function onAccept(Socket $socket): void
    {
        $this->registerOnce();
        $this->pool->setAvailable($this->workerIndex, false);
        try {
            $packet = PacketReader::read($socket);
            if ($packet === false) {
                return;
            }
            $command = Protocol::decodeCommand($packet);
            unset($packet);
            if ($command === null) {
                $socket->sendAll(Protocol::pack(Protocol::INVALID_REQUEST), 1);
                return;
            }
            $expireTime = $command->getExpireTime();
            if ($expireTime === null || !is_finite($expireTime)) {
                return;
            }

            $deadline = new Deadline($expireTime);
            if ($deadline->isExpired()) {
                return;
            }
            $reply = $this->execute($command, $deadline);
            $remaining = $deadline->remaining();
            if ($reply !== null && $remaining > 0) {
                $socket->sendAll($reply, $remaining);
            }
        } finally {
            $socket->close();
            if ($this->retiring) {
                $this->isShutDown = true;
                $this->pool->unregister($this->workerIndex);
                Process::kill(getmypid(), SIGTERM);
            } else {
                $this->pool->setAvailable($this->workerIndex, true);
            }
        }
    }

    private function execute(Command $command, Deadline $deadline): ?string
    {
        $taskId = $command->getTaskId();
        if ($taskId !== null && (
            $this->getConfig()->isAsyncCallback() || !$this->tasks?->start($this->workerIndex, $taskId, $deadline)
        )) {
            return Protocol::pack(Protocol::LIFE_LIMIT_UNAVAILABLE);
        }

        try {
            // A timeout can race with publishing the ID.
            if ($deadline->isExpired()) {
                return null;
            }
            $driver = $this->config->getDriver();
            $limit = $this->config->getMaxExecuteNum();
            if ($limit > 0 && ++$this->executed >= $limit) {
                $this->retiring = true;
            }
            $result = $driver->__hook($command);
            if ($deadline->isExpired()) {
                return null;
            }
            try {
                return Protocol::encode($result);
            } catch (\Throwable) {
                return Protocol::pack(Protocol::INVALID_RESPONSE);
            }
        } finally {
            if ($taskId !== null && !$this->tasks->finish($this->workerIndex, $taskId)) {
                // A pending signal must never affect a subsequent call.
                $this->retiring = true;
            }
        }
    }
}
