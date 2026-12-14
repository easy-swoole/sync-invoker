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
        if ($allocation instanceof Response) {
            return $allocation;
        }

        [$slot, $token] = $allocation;
        try {
            $command = new Command($name, $arguments, $deadline->expireTime, $this->limitWorkerLife);
            $packet = Protocol::encodeRequest($command, $token);
            // A custom serializer may yield to another coroutine.
            if (Coroutine::getCid() >= 0 && Coroutine::isCanceled()) {
                return Response::canceled();
            }
            if ($packet === null) {
                return $deadline->isExpired() ? Response::timeout() : Response::transportError('Could not encode request');
            }
            return UnixClient::exchange($slot->socketPath, $packet, WorkerSlot::deliveryDeadline($token), $deadline);
        } finally {
            // Once the worker accepts the header, this CAS can no longer free the slot.
            $slot->cancel($token);
        }
    }

    /** @return array{WorkerSlot, int}|Response */
    private function acquire(Deadline $deadline): array|Response
    {
        $inCoroutine = Coroutine::getCid() >= 0;
        if ($inCoroutine && Coroutine::isCanceled()) {
            return Response::canceled();
        }
        while (!$deadline->isExpired()) {
            $allocation = $this->registry->tryAcquire($deadline);
            if ($allocation !== null) {
                return $allocation;
            }

            $remaining = $deadline->remaining();
            if ($remaining < 0.001) {
                break;
            }
            // Leave time for another attempt without scheduling sub-millisecond timers.
            $wait = min(self::ACQUIRE_INTERVAL, max(0.001, $remaining / 2));
            if (!$inCoroutine) {
                usleep((int) ceil($wait * 1e6));
            } elseif (Coroutine::sleep($wait) === false || Coroutine::isCanceled()) {
                return Response::canceled();
            }
        }
        return Response::timeout();
    }
}
