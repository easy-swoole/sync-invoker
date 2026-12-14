<?php

namespace EasySwoole\SyncInvoker\Client;

use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Process\WorkerPool;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\UnixClient;
use Swoole\Table;

class Client
{
    private bool $limitWorkerLife = false;
    private WorkerPool $pool;

    /** @param array<int, string> $sockets */
    public function __construct(
        private array $sockets,
        Table $workerTable,
        private float $timeout,
        private ?TaskRegistry $tasks = null
    ) {
        $this->pool = new WorkerPool($workerTable, $tasks);
    }

    public function limitWorkerLife(): self
    {
        if ($this->tasks === null) {
            throw new \LogicException('limitWorkerLife requires a shared task registry');
        }
        $client = clone $this;
        $client->limitWorkerLife = true;
        return $client;
    }

    public function __call(string $name, array $arguments): Response
    {
        $deadline = Deadline::after($this->timeout);
        $workerId = $this->pool->waitForWorker($this->sockets, $deadline);
        if ($workerId === null) {
            return $this->timeoutResponse();
        }

        $command = new Command();
        $command->setArg($arguments);
        $command->setAction($name);
        $command->setExpireTime($deadline->expireTime);
        if ($this->limitWorkerLife) {
            $command->setTaskId($this->tasks->nextId());
        }
        try {
            $packet = Protocol::encode($command);
        } catch (\Throwable) {
            return $deadline->isExpired()
                ? $this->timeoutResponse()
                : new Response(ResponseStatus::TransportError, msg: 'Could not encode request');
        }
        $response = $this->exchange($workerId, $packet, $deadline);
        $taskId = $command->getTaskId();
        if ($taskId !== null && $response->status === ResponseStatus::Timeout) {
            $this->pool->terminateIfRunning($workerId, $taskId);
        }
        return $response;
    }

    private function exchange(int $workerId, string $packet, Deadline $deadline): Response
    {
        $remaining = $deadline->remaining();
        if ($remaining <= 0) {
            return $this->timeoutResponse();
        }
        $client = new UnixClient($this->sockets[$workerId], $remaining);
        try {
            if (!$client->isConnected()) {
                return $this->socketFailure($client, $deadline, 'connect');
            }

            $remaining = $deadline->remaining();
            if ($remaining <= 0) {
                return $this->timeoutResponse();
            }
            if ($client->send($packet, $remaining) !== strlen($packet)) {
                return $this->socketFailure($client, $deadline, 'send request');
            }

            $data = $client->recv($deadline);
            if ($data === false || $data === '') {
                return $this->socketFailure($client, $deadline, 'receive response');
            }
            if ($deadline->isExpired()) {
                return $this->timeoutResponse();
            }

            $response = Protocol::decodeResponse($data);
            return $deadline->isExpired() ? $this->timeoutResponse() : $response;
        } finally {
            $client->close();
        }
    }

    private function timeoutResponse(): Response
    {
        return new Response(ResponseStatus::Timeout, msg: 'Call deadline exceeded');
    }

    private function socketFailure(UnixClient $client, Deadline $deadline, string $operation): Response
    {
        $error = $client->getErrorCode();
        if ($deadline->isExpired() || (defined('SOCKET_ETIMEDOUT') && $error === SOCKET_ETIMEDOUT)) {
            return $this->timeoutResponse();
        }

        return new Response(ResponseStatus::TransportError, msg: "Could not {$operation} (socket error {$error})");
    }
}
