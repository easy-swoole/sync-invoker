<?php

namespace EasySwoole\SyncInvoker\Support;

final class Deadline
{
    public function __construct(public readonly float $expireTime)
    {
    }

    public static function after(float $seconds): self
    {
        return new self(hrtime(true) / 1e9 + $seconds);
    }

    public function nanoseconds(): int
    {
        $nanos = ceil($this->expireTime * 1e9);
        return $nanos >= PHP_INT_MAX ? PHP_INT_MAX : (int) $nanos;
    }

    public function remaining(): float
    {
        return $this->expireTime - hrtime(true) / 1e9;
    }

    public function isExpired(): bool
    {
        return $this->remaining() <= 0;
    }
}
