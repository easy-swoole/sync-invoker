<?php

namespace EasySwoole\SyncInvoker\Client;

use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Process\WorkerSlot;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\UnixClient;
use Swoole\Coroutine;

class Client
{
    private const ACQUIRE_INTERVAL = 0.05;
    private bool $limitWorkerLife = false;

    public function __construct(private WorkerRegistry $registry, private float $timeout = 15.0)
    {
    }

    public function limitWorkerLife(): self
    {
        $client = clone $this;
        $client->limitWorkerLife = true;
        return $client;
    }

    public function __call(string $name, array $arguments): Response
    {
        $deadline = Deadline::after($this->timeout);
        $allocation = $this->acquire($deadline);
        if ($allocation === null) {
            return Response::timeout();
        }

        [$slot, $token] = $allocation;
        try {
            $command = new Command($name, $arguments, $deadline->expireTime, $this->limitWorkerLife);
            try {
                $packet = Protocol::encodeRequest($command, $token);
            } catch (\Throwable) {
                return $deadline->isExpired() ? Response::timeout() : Response::transportError('Could not encode request');
            }
            return UnixClient::exchange($slot->socketPath, $packet, WorkerSlot::deliveryDeadline($token), $deadline);
        } finally {
            // Once the worker accepts the header, this CAS can no longer free the slot.
            $slot->cancel($token);
        }
    }

    /** @return array{WorkerSlot, int}|null */
    private function acquire(Deadline $deadline): ?array
    {
        while (!$deadline->isExpired()) {
            $allocation = $this->registry->tryAcquire($deadline);
            if ($allocation !== null) {
                return $allocation;
            }
            $wait = min(self::ACQUIRE_INTERVAL, $deadline->remaining());
            // Swoole timers have a 1 ms minimum. Never round past the call deadline.
            if ($wait < 0.001) {
                break;
            }
            if (Coroutine::getCid() >= 0) {
                Coroutine::sleep($wait);
            } else {
                usleep((int) ceil($wait * 1e6));
            }
        }
        return null;
    }
}
