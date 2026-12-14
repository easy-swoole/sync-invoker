<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\PacketReader;
use Swoole\Coroutine\Socket;
use Swoole\Event;
use Swoole\Process;

class Worker extends AbstractUnixProcess
{
    private Config $config;
    private WorkerRegistry $registry;
    private int $workerIndex;
    private int $executed = 0;
    private bool $retiring = false;
    private WorkerSlot $slot;

    public function run(mixed $arg): void
    {
        $this->config = $arg['config'];
        $this->workerIndex = $arg['workerIndex'];
        $this->registry = $arg['registry'];
        $this->slot = $this->registry->slot($this->workerIndex);
        $this->registry->unregister($this->workerIndex);
        $onStart = $this->config->getOnWorkerStart();
        if ($onStart !== null) {
            $onStart($this);
        }
        if ($this->isShutDown) {
            return;
        }

        $path = $this->getConfig()->getSocketFile();
        if (is_link($path) || (file_exists($path) && filetype($path) !== 'socket')) {
            throw new \RuntimeException("Refusing to replace non-socket file {$path}");
        }
        $mask = umask(0177);
        try {
            // AbstractUnixProcess sets socketServer after listen(), then yields in accept().
            Event::defer(function () use (&$mask): void {
                if ($mask !== null) {
                    umask($mask);
                    $mask = null;
                }
                if (!$this->isShutDown && isset($this->socketServer)) {
                    $this->registry->register($this->workerIndex, getmypid());
                }
            });
            parent::run($arg);
        } finally {
            if ($mask !== null) {
                umask($mask);
            }
            $this->registry->unregister($this->workerIndex);
            if ($this->retiring) {
                Process::kill(getmypid(), SIGTERM);
            }
        }
    }

    protected function onShutDown(): void
    {
        $this->isShutDown = true;
        if (isset($this->slot)) {
            $this->slot->offline();
        }
        if (isset($this->socketServer)) {
            parent::onShutDown();
        }
    }

    public function onAccept(Socket $socket): void
    {
        $accepted = false;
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
            $accepted = $this->slot->accept($command->getReservationId());
            if (!$accepted) {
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
        } catch (\Throwable $failure) {
            // AbstractProcess rethrows unhandled errors. Never advertise a dying worker.
            $this->slot->offline();
            throw $failure;
        } finally {
            $socket->close();
            if ($this->retiring) {
                $this->slot->offline();
                $this->isShutDown = true;
            } elseif ($accepted) {
                $this->slot->complete();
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
