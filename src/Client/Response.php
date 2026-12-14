<?php

namespace EasySwoole\SyncInvoker\Client;

final class Response
{
    public function __construct(
        public readonly ResponseStatus $status,
        public readonly mixed $result = null,
        public readonly string $msg = '',
    ) {
    }

    public static function ok(mixed $result): self
    {
        return new self(ResponseStatus::Ok, $result);
    }

    public static function timeout(): self
    {
        return new self(ResponseStatus::Timeout, msg: 'Call deadline exceeded');
    }

    public static function canceled(): self
    {
        return self::transportError('Call canceled before delivery');
    }

    public static function transportError(string $message): self
    {
        return new self(ResponseStatus::TransportError, msg: $message);
    }
}
