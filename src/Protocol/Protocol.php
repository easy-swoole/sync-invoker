<?php

namespace EasySwoole\SyncInvoker\Protocol;

use EasySwoole\SyncInvoker\Client\Response;
use EasySwoole\SyncInvoker\Client\ResponseStatus;

class Protocol
{
    public const HEADER_SIZE = 4;
    // Single-byte control replies cannot collide with serialized PHP values.
    public const LIFE_LIMIT_UNAVAILABLE = 'L';
    public const INVALID_REQUEST = 'D';
    public const INVALID_RESPONSE = 'E';

    public static function pack(string $data): string
    {
        $length = strlen($data);
        if ($length > 0xffffffff) {
            throw new \LengthException('Packet body exceeds the 32-bit protocol length');
        }
        return pack('N', $length) . $data;
    }

    public static function packDataLength(string $head): int
    {
        return unpack('N', $head)[1];
    }

    public static function unpack(string $data): string
    {
        return substr($data, self::HEADER_SIZE);
    }

    public static function encode(mixed $value): string
    {
        return self::pack(serialize($value));
    }

    public static function decodeCommand(string $packet): ?Command
    {
        try {
            $command = @unserialize(self::unpack($packet));
        } catch (\Throwable) {
            return null;
        }
        return $command instanceof Command ? $command : null;
    }

    public static function decodeResponse(string $packet): Response
    {
        $payload = self::unpack($packet);
        $error = match ($payload) {
            self::LIFE_LIMIT_UNAVAILABLE => 'limitWorkerLife requires a synchronous worker with asyncAccept=false',
            self::INVALID_REQUEST => 'Worker could not decode request',
            self::INVALID_RESPONSE => 'Worker could not encode response',
            default => null,
        };
        if ($error !== null) {
            return new Response(ResponseStatus::TransportError, msg: $error);
        }

        try {
            $result = @unserialize($payload);
        } catch (\Throwable) {
            return new Response(ResponseStatus::TransportError, msg: 'Could not decode worker response');
        }
        if ($result === false && $payload !== 'b:0;') {
            return new Response(ResponseStatus::TransportError, msg: 'Invalid worker response');
        }
        return new Response(ResponseStatus::Ok, $result);
    }
}
