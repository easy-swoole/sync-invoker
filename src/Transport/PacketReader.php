<?php

namespace EasySwoole\SyncInvoker\Transport;

use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Coroutine\Socket;

final class PacketReader
{
    public static function readResponse(Socket $socket, Deadline $deadline): string|false
    {
        $header = self::readBytes($socket, Protocol::RESPONSE_HEADER_SIZE, $deadline);
        if ($header === false) {
            return false;
        }
        return self::readBytes($socket, unpack('N', $header)[1], $deadline);
    }

    public static function readBytes(Socket $socket, int $length, Deadline $deadline): string|false
    {
        if ($length <= 0) {
            return false;
        }
        $data = '';
        while ($length > 0) {
            $remaining = $deadline->remaining();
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
