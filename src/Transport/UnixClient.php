<?php

namespace EasySwoole\SyncInvoker\Transport;

use EasySwoole\SyncInvoker\Client\Response;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class UnixClient
{
    public static function exchange(string $path, string $packet, Deadline $delivery, Deadline $call): Response
    {
        // The reservation ID has millisecond precision. Never extend the caller's budget.
        if ($call->expireTime <= $delivery->expireTime) {
            $delivery = $call;
        }
        $socket = new Socket(AF_UNIX, SOCK_STREAM, 0);
        try {
            $remaining = $delivery->remaining();
            $connected = $remaining > 0 && $socket->connect($path, 0, $remaining);
            if (Coroutine::getCid() >= 0 && Coroutine::isCanceled()) {
                return Response::canceled();
            }
            if (!$connected) {
                return self::failure($socket, $call, 'connect', $delivery);
            }

            $remaining = $delivery->remaining();
            if ($remaining <= 0 || $socket->sendAll($packet, $remaining) !== strlen($packet)) {
                return self::failure($socket, $call, 'send request', $delivery);
            }

            $body = PacketReader::readResponse($socket, $call, $error);
            if ($body === false) {
                if ($error !== null) {
                    return $call->isExpired() ? Response::timeout() : Response::transportError($error);
                }
                return self::failure($socket, $call, 'receive response');
            }
        } finally {
            $socket->close();
        }

        if ($call->isExpired()) {
            return Response::timeout();
        }
        $response = Protocol::decodeResponse($body);
        return $call->isExpired() ? Response::timeout() : $response;
    }

    private static function failure(Socket $socket, Deadline $call, string $operation, ?Deadline $delivery = null): Response
    {
        $error = $socket->errCode;
        $timedOut = defined('SOCKET_ETIMEDOUT') && $error === SOCKET_ETIMEDOUT;
        if ($call->isExpired() || ($timedOut && ($delivery === null || $delivery === $call))) {
            return Response::timeout();
        }
        if ($delivery !== null && ($delivery->isExpired() || $timedOut)) {
            return Response::transportError('Worker reservation expired before delivery');
        }
        return Response::transportError("Could not {$operation} (socket error {$error})");
    }
}
