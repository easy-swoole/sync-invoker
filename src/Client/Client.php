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
            return $this->timeoutResponse();
        }
        [$slot, $token] = $allocation;
        try {
            return $this->dispatch($name, $arguments, $deadline, $slot->socketPath, $token);
        } finally {
            // Only a token still waiting for acceptance can be released by its caller.
            $slot->cancel($token);
        }
    }

    /** @return array{WorkerSlot, int}|null */
    private function acquire(Deadline $deadline): ?array
    {
        $slots = $this->registry->slots();
        $count = count($slots);
        while (!$deadline->isExpired()) {
            $start = random_int(0, $count - 1);
            for ($i = 0; $i < $count; ++$i) {
                $slot = $slots[($start + $i) % $count];
                $token = $slot->reserve($deadline);
                if ($token !== null) {
                    return [$slot, $token];
                }
            }
            $wait = min(self::ACQUIRE_INTERVAL, $deadline->remaining());
            if ($wait > 0) {
                if (Coroutine::getCid() >= 0) {
                    Coroutine::sleep($wait);
                } else {
                    usleep((int) ceil($wait * 1e6));
                }
            }
        }
        return null;
    }

    private function dispatch(string $name, array $arguments, Deadline $deadline, string $path, int $token): Response
    {
        $command = new Command();
        $command->setReservationId($token);
        $command->setArg($arguments);
        $command->setAction($name);
        $command->setExpireTime($deadline->expireTime);
        $command->setLimitWorkerLife($this->limitWorkerLife);
        try {
            $packet = Protocol::encode($command);
        } catch (\Throwable) {
            return $deadline->isExpired()
                ? $this->timeoutResponse()
                : new Response(ResponseStatus::TransportError, msg: 'Could not encode request');
        }
        if (!$deadline->isExpired() && WorkerSlot::expiresAt($token) <= hrtime(true)) {
            return new Response(ResponseStatus::TransportError, msg: 'Worker reservation expired before delivery');
        }
        return $this->exchange($path, $packet, $deadline);
    }

    private function exchange(string $path, string $packet, Deadline $deadline): Response
    {
        $remaining = $deadline->remaining();
        if ($remaining <= 0) {
            return $this->timeoutResponse();
        }
        $client = new UnixClient($path, $remaining);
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
