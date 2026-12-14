<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\PacketReader;
use EasySwoole\SyncInvoker\Transport\UnixListener;
use Swoole\Coroutine\Socket;
use Swoole\Process;

class Worker extends AbstractProcess
{
    private Config $config;
    private WorkerRegistry $registry;
    private int $workerIndex;
    private int $executed = 0;
    private bool $retiring = false;
    private bool $stopping = false;

    public function run(mixed $arg): void
    {
        $this->config = $arg['config'];
        $this->workerIndex = $arg['workerIndex'];
        $this->registry = $arg['registry'];
        /** @var UnixListener $listener */
        $listener = $arg['listener'];

        // A killed worker never ran its cleanup. Reset its slot before publishing a new PID.
        $this->registry->unregister($this->workerIndex);
        $onStart = $this->config->getOnWorkerStart();
        if ($onStart !== null) {
            $onStart($this);
        }

        $this->registry->register($this->workerIndex, getmypid());
        try {
            while (!$this->stopping && !$this->retiring) {
                $socket = $listener->accept();
                if ($socket !== false) {
                    $this->onAccept($socket);
                }
            }
        } finally {
            $this->registry->unregister($this->workerIndex);
            if ($this->retiring && !$this->stopping) {
                Process::kill(getmypid(), SIGTERM);
            }
        }
    }

    protected function onShutDown(): void
    {
        $this->stopping = true;
    }

    public function onAccept(Socket $socket): void
    {
        $this->registry->setAvailable($this->workerIndex, false);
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
            if (!$this->retiring && !$this->stopping) {
                $this->registry->setAvailable($this->workerIndex, true);
            }
        }
    }

    private function execute(Command $command, Deadline $deadline): ?string
    {
        $taskId = $command->shouldLimitWorkerLife()
            ? $this->registry->start($this->workerIndex, $deadline)
            : null;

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
            if ($taskId !== null && !$this->registry->finish($this->workerIndex, $taskId)) {
                // A pending signal must never affect a subsequent call.
                $this->retiring = true;
            }
        }
    }
}
