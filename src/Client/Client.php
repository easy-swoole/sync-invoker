<?php

namespace EasySwoole\SyncInvoker\Client;

use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\UnixClient;
use Swoole\Table;

class Client
{
    private bool $limitWorkerLife = false;
    private string $socket;

    /**
     * SyncInvoker passes one shared socket path. Accept the 2.2.5 constructor
     * arguments for callers that instantiate Client directly.
     * @param string|array<int, string> $sockets
     */
    public function __construct(
        string|array $sockets,
        ?Table $workerTable = null,
        private float $timeout = 15.0
    ) {
        if (is_array($sockets)) {
            if ($sockets === []) {
                throw new \InvalidArgumentException('A Unix socket path is required');
            }
            $sockets = $sockets[array_rand($sockets)];
        }
        $this->socket = $sockets;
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
        $command = new Command();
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
        return $this->exchange($packet, $deadline);
    }

    private function exchange(string $packet, Deadline $deadline): Response
    {
        $remaining = $deadline->remaining();
        if ($remaining <= 0) {
            return $this->timeoutResponse();
        }
        $client = new UnixClient($this->socket, $remaining);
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
