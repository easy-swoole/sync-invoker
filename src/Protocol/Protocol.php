<?php

namespace EasySwoole\SyncInvoker\Protocol;

use EasySwoole\SyncInvoker\Client\Response;

final class Protocol
{
    public const REQUEST_HEADER_SIZE = 12;
    public const RESPONSE_HEADER_SIZE = 4;
    // Single-byte control replies cannot collide with serialized PHP values.
    public const INVALID_REQUEST = 'D';
    public const INVALID_RESPONSE = 'E';

    public static function encodeRequest(Command $command, int $token): string
    {
        $body = serialize($command);
        return pack('NJ', self::length($body), $token) . $body;
    }

    /** @return array{length: int, token: int} */
    public static function requestHeader(string $header): array
    {
        return unpack('Nlength/Jtoken', $header);
    }

    private static function length(string $body): int
    {
        $length = strlen($body);
        if ($length > 0xffffffff) {
            throw new \LengthException('Packet body exceeds the 32-bit protocol length');
        }
        return $length;
    }

    public static function decodeCommand(string $body, int $token): ?Command
    {
        try {
            $command = @unserialize($body);
        } catch (\Throwable) {
            return null;
        }
        if (!$command instanceof Command) {
            return null;
        }
        $command->setReservationId($token);
        return $command;
    }

    public static function pack(string $body): string
    {
        return pack('N', self::length($body)) . $body;
    }

    public static function encodeResponse(mixed $result): string
    {
        try {
            return self::pack(serialize($result));
        } catch (\Throwable) {
            return self::pack(self::INVALID_RESPONSE);
        }
    }

    public static function decodeResponse(string $body): Response
    {
        $error = match ($body) {
            self::INVALID_REQUEST => 'Worker could not decode request',
            self::INVALID_RESPONSE => 'Worker could not encode response',
            default => null,
        };
        if ($error !== null) {
            return Response::transportError($error);
        }
        try {
            $result = @unserialize($body);
        } catch (\Throwable) {
            return Response::transportError('Could not decode worker response');
        }
        if ($result === false && $body !== 'b:0;') {
            return Response::transportError('Invalid worker response');
        }
        return Response::ok($result);
    }
}
