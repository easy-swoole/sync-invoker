<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\UnixProcessConfig;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\PacketReader;
use Swoole\Coroutine\Socket;
use Swoole\Process;

class Worker extends AbstractUnixProcess
{
    private const ERROR_RESPONSE_TIMEOUT = 0.05;

    private bool $stopping = false;
    private int $executed = 0;
    private bool $retiring = false;

    public function __construct(private Config $config, int $index, private WorkerSlot $slot)
    {
        $group = $config->getServerName() . '.SyncInvoker';
        $name = "{$group}.Worker.{$index}";
        $process = new UnixProcessConfig($slot->socketPath, $name);
        $process->setAsyncCallback(false);
        $process->setProcessGroup($group);
        $process->setProcessName($name);
        $process->setArg(['workerIndex' => $index, 'config' => $config]);
        parent::__construct($process);
    }

    /** Called by the owner after reaping the worker and before starting a replacement. */
    public function cleanupAfterExit(int $pid): void
    {
        if ($this->slot->pid() === $pid) {
            $this->slot->unregister();
        }
    }

    protected function run(mixed $arg): void
    {
        // A killed worker cannot clear its own state. Reset before publishing a new PID.
        $this->slot->unregister();
        $onStart = $this->config->getOnWorkerStart();
        if ($onStart !== null) {
            $onStart($this);
        }
        if ($this->stopping) {
            return;
        }

        // Process enters acceptLoop() only after run() returns.
        $mask = umask(0177);
        try {
            parent::run($arg);
        } finally {
            umask($mask);
        }
    }

    protected function onListenReady(): void
    {
        if ($this->stopping) {
            $this->closeSocketServer();
            return;
        }
        $this->slot->register(getmypid());
    }

    protected function acceptLoop(bool $asyncCallback): void
    {
        try {
            parent::acceptLoop($asyncCallback);
        } finally {
            $this->slot->unregister();
            if ($this->retiring && !$this->stopping) {
                // Closing the listener alone would leave the Process heartbeat active.
                Process::kill(getmypid(), SIGTERM);
            }
        }
    }

    protected function onShutDown(): void
    {
        $this->stopping = true;
        // Keep the running task visible to the watchdog until the serial loop exits.
        $this->slot->offline();
        parent::onShutDown();
    }

    protected function onAccept(Socket $socket): void
    {
        $accepted = false;
        try {
            $delivery = $this->slot->pendingDeadline();
            if ($delivery === null) {
                return;
            }
            $header = PacketReader::readBytes($socket, Protocol::REQUEST_HEADER_SIZE, $delivery);
            if ($header === false) {
                return;
            }
            ['length' => $length, 'token' => $token] = Protocol::requestHeader($header);
            $accepted = $this->slot->accept($token);
            if ($accepted) {
                $this->handleRequest($socket, $length, $delivery);
            }
        } catch (\Throwable $failure) {
            // AbstractProcess rethrows unhandled errors. Never advertise a dying worker.
            $this->slot->offline();
            throw $failure;
        } finally {
            $socket->close();
            if ($this->retiring) {
                $this->closeSocketServer();
            } elseif ($accepted) {
                $this->slot->complete();
            }
        }
    }

    private function handleRequest(Socket $socket, int $length, Deadline $delivery): void
    {
        $body = PacketReader::readBytes($socket, $length, $delivery);
        if ($body === false || $delivery->isExpired()) {
            return;
        }

        $command = Protocol::decodeCommand($body);
        unset($body);
        $expires = $command?->getExpireTime();
        if ($expires === null || !is_finite($expires)) {
            $socket->sendAll(Protocol::pack(Protocol::INVALID_REQUEST), self::ERROR_RESPONSE_TIMEOUT);
            return;
        }

        $deadline = new Deadline($expires);
        if ($deadline->isExpired()) {
            return;
        }
        $reply = $this->execute($command, $deadline);
        $remaining = $deadline->remaining();
        if ($reply !== null && $remaining > 0) {
            $socket->sendAll($reply, $remaining);
        }
    }

    private function execute(Command $command, Deadline $deadline): ?string
    {
        $taskId = $command->shouldLimitWorkerLife()
            ? $this->slot->startTask($deadline)
            : null;

        try {
            // A timeout can race with publishing the ID.
            if ($deadline->isExpired()) {
                return null;
            }
            return $this->invokeDriver($command, $deadline);
        } finally {
            if ($taskId !== null && !$this->slot->finishTask($taskId)) {
                // A pending signal must never affect a subsequent call.
                $this->retiring = true;
            }
        }
    }

    // Release the local result (including its destructor) before execute() clears the watchdog.
    private function invokeDriver(Command $command, Deadline $deadline): ?string
    {
        $limit = $this->config->getMaxExecuteNum();
        if ($limit > 0 && ++$this->executed >= $limit) {
            $this->retiring = true;
        }
        $result = $this->config->getDriver()->__hook($command);
        return $deadline->isExpired() ? null : Protocol::encodeResponse($result);
    }
}
