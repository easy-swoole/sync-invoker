<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Atomic\Long;

/** One CAS word publishes both the reservation identity and its expiry. */
final class WorkerSlot
{
    private const OFFLINE = -2;
    private const BUSY = -1;
    private const IDLE = 0;
    private const RESERVATION_MS = 500;
    // Positive tokens contain monotonic milliseconds and a per-worker sequence.
    private const SEQUENCE_BITS = 20;
    private const SEQUENCE_MASK = (1 << self::SEQUENCE_BITS) - 1;

    private Long $state;
    private Long $sequence;

    public function __construct(public readonly string $socketPath)
    {
        $this->state = new Long(self::OFFLINE);
        $this->sequence = new Long();
    }

    public function offline(): void
    {
        $this->state->set(self::OFFLINE);
    }

    public function ready(): void
    {
        $this->state->cmpset(self::OFFLINE, self::IDLE);
    }

    public function isIdle(): bool
    {
        return $this->state->get() === self::IDLE;
    }

    public function reserve(Deadline $deadline): ?int
    {
        if (!$this->isIdle()) {
            return null;
        }

        $now = intdiv(hrtime(true), 1_000_000);
        $expires = min($now + self::RESERVATION_MS, intdiv($deadline->nanoseconds(), 1_000_000));
        if ($expires <= $now) {
            return null;
        }
        $token = ($expires << self::SEQUENCE_BITS) | ($this->sequence->add(1) & self::SEQUENCE_MASK);
        return $this->state->cmpset(self::IDLE, $token) ? $token : null;
    }

    public static function expiresAt(int $token): int
    {
        return ($token >> self::SEQUENCE_BITS) * 1_000_000;
    }

    public function cancel(int $token): bool
    {
        return $token > 0 && $this->state->cmpset($token, self::IDLE);
    }

    public function reclaim(int $nowNanos): void
    {
        $token = $this->state->get();
        if ($token > 0 && self::expiresAt($token) <= $nowNanos) {
            $this->cancel($token);
        }
    }

    public function accept(int $token): bool
    {
        if ($token <= 0 || !$this->state->cmpset($token, self::BUSY)) {
            return false;
        }
        // A delayed caller might arrive before the next watchdog tick.
        if (self::expiresAt($token) <= hrtime(true)) {
            $this->complete();
            return false;
        }
        return true;
    }

    public function complete(): void
    {
        $this->state->cmpset(self::BUSY, self::IDLE);
    }
}
