<?php

namespace EasySwoole\SyncInvoker\Transport;

use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Coroutine\Socket;

final class PacketReader
{
    // The request deadline is inside the body, so the worker limits idle time between reads.
    private const IDLE_TIMEOUT = 1.0;

    public static function read(Socket $socket, ?Deadline $deadline = null): string|false
    {
        $header = self::readBytes($socket, Protocol::HEADER_SIZE, $deadline);
        if ($header === false) {
            return false;
        }
        $length = Protocol::packDataLength($header);
        if ($length === 0) {
            return false;
        }
        return self::readBytes($socket, $length, $deadline, $header);
    }

    public static function readBody(Socket $socket, int $length, float $timeout): string|false
    {
        return self::readBytes($socket, $length, Deadline::after($timeout));
    }

    private static function readBytes(
        Socket $socket,
        int $length,
        ?Deadline $deadline,
        string $data = ''
    ): string|false
    {
        while ($length > 0) {
            $remaining = $deadline?->remaining() ?? self::IDLE_TIMEOUT;
            if ($remaining <= 0) {
                return false;
            }
            $chunk = $socket->recv(min($length, 65536), $remaining);
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $data .= $chunk;
            $length -= strlen($chunk);
        }
        return $data;
    }
}
