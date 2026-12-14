<?php

namespace EasySwoole\SyncInvoker\Transport;

use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Coroutine\Socket;

final class PacketReader
{
    public static function readResponse(Socket $socket, Deadline $deadline, ?string &$error = null): string|false
    {
        $error = null;
        $body = false;
        $header = self::readBytes($socket, Protocol::RESPONSE_HEADER_SIZE, $deadline, $eof);
        if ($header !== false) {
            $length = unpack('N', $header)[1];
            if ($length === 0) {
                $error = 'Invalid worker response length';
                return false;
            }
            $body = self::readBytes($socket, $length, $deadline, $eof);
        }
        if ($eof) {
            $error = 'Worker closed connection before completing response';
        }
        return $body;
    }

    public static function readBytes(Socket $socket, int $length, Deadline $deadline, ?bool &$eof = null): string|false
    {
        $eof = false;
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
                $eof = $chunk === '';
                return false;
            }
            $data .= $chunk;
            $length -= strlen($chunk);
        }
        return $data;
    }
}
