<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\Component\Process\Socket\UnixProcessConfig;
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
    private const ERROR_RESPONSE_TIMEOUT = 0.05;

    private int $executed = 0;
    private bool $retiring = false;

    public function __construct(private Config $config, int $index, private WorkerSlot $slot)
    {
        $group = $config->getServerName() . '.SyncInvoker';
        $process = new UnixProcessConfig();
        $process->setSocketFile($slot->socketPath);
        $process->setAsyncCallback(false);
        $process->setProcessGroup($group);
        $process->setProcessName("{$group}.Worker.{$index}");
        $process->setArg(['workerIndex' => $index, 'config' => $config]);
        parent::__construct($process);
    }

    public function run(mixed $arg): void
    {
        // A killed worker cannot clear its own state. Reset before publishing a new PID.
        $this->slot->unregister();
        $onStart = $this->config->getOnWorkerStart();
        if ($onStart !== null) {
            $onStart($this);
        }
        if ($this->isShutDown) {
            return;
        }

        try {
            $this->listen($arg);
        } finally {
            $this->slot->unregister();
            if ($this->retiring) {
                Process::kill(getmypid(), SIGTERM);
            }
        }
    }

    private function listen(mixed $arg): void
    {
        $path = $this->slot->socketPath;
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
                    $this->slot->register(getmypid());
                }
            });
            parent::run($arg);
        } finally {
            if ($mask !== null) {
                umask($mask);
            }
        }
    }

    protected function onShutDown(): void
    {
        $this->isShutDown = true;
        $this->slot->offline();
        if (isset($this->socketServer)) {
            parent::onShutDown();
        }
    }

    public function onAccept(Socket $socket): void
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
                $this->slot->offline();
                $this->isShutDown = true;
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
        if ($command === null || $expires === null || !is_finite($expires)) {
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
