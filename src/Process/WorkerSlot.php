<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Support\Deadline;
use Swoole\Atomic\Long;

/** All fields are shared across forks. Sequences survive worker restarts. */
final class WorkerSlot
{
    private const OFFLINE = -2;
    private const BUSY = -1;
    private const IDLE = 0;
    private const RESERVATION_MS = 500;
    // Positive tokens contain monotonic milliseconds and a per-worker sequence.
    private const SEQUENCE_BITS = 20;
    private const SEQUENCE_MASK = (1 << self::SEQUENCE_BITS) - 1;

    private Long $pid;
    private Long $state;
    private Long $reservationSequence;
    private Long $taskSequence;
    // 0 = no watched task, positive = executing, negative = termination claimed.
    private Long $runningTaskId;
    private Long $executionDeadline;

    public function __construct(public readonly string $socketPath)
    {
        $this->pid = new Long();
        $this->state = new Long(self::OFFLINE);
        $this->reservationSequence = new Long();
        $this->taskSequence = new Long();
        $this->runningTaskId = new Long();
        $this->executionDeadline = new Long();
    }

    public function register(int $pid): void
    {
        $this->pid->set($pid);
        $this->state->cmpset(self::OFFLINE, self::IDLE);
    }

    public function unregister(): void
    {
        $this->offline();
        $this->runningTaskId->set(0);
        $this->executionDeadline->set(0);
        $this->pid->set(0);
    }

    public function pid(): int
    {
        return $this->pid->get();
    }

    public function offline(): void
    {
        $this->state->set(self::OFFLINE);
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
        $token = ($expires << self::SEQUENCE_BITS) | ($this->reservationSequence->add(1) & self::SEQUENCE_MASK);
        return $this->state->cmpset(self::IDLE, $token) ? $token : null;
    }

    public static function expiresAt(int $token): int
    {
        return ($token >> self::SEQUENCE_BITS) * 1_000_000;
    }

    public static function deliveryDeadline(int $token): Deadline
    {
        return new Deadline(self::expiresAt($token) / 1e9);
    }

    // A partial header must not outlive the reservation observed at accept().
    public function pendingDeadline(): ?Deadline
    {
        $token = $this->state->get();
        return $token > 0 ? self::deliveryDeadline($token) : null;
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

    public function startTask(Deadline $deadline): int
    {
        if ($this->runningTaskId->get() !== 0) {
            throw new \LogicException('Worker already has a running task');
        }
        $id = $this->taskSequence->add(1);
        $this->executionDeadline->set($deadline->nanoseconds());
        $this->runningTaskId->set($id);
        return $id;
    }

    public function finishTask(int $id): bool
    {
        if (!$this->runningTaskId->cmpset($id, 0)) {
            return false;
        }
        $this->executionDeadline->set(0);
        return true;
    }

    public function expiredTask(int $nowNanos): ?int
    {
        $id = $this->runningTaskId->get();
        if ($id <= 0) {
            return null;
        }
        $deadline = $this->executionDeadline->get();
        return $deadline > 0 && $deadline <= $nowNanos ? $id : null;
    }

    public function claimTimeout(int $id): ?int
    {
        // Read PID first. A replacement resets the task before publishing its PID.
        $pid = $this->pid();
        if ($id <= 0 || $pid <= 1 || $pid === getmypid() || !$this->runningTaskId->cmpset($id, -$id)) {
            return null;
        }
        return $pid;
    }

    public function isTerminating(): bool
    {
        return $this->runningTaskId->get() < 0;
    }

    public function cancelTermination(int $id): void
    {
        $this->runningTaskId->cmpset(-$id, $id);
    }

    public function retryInterruptedClaim(): void
    {
        $id = $this->runningTaskId->get();
        if ($id < 0) {
            $this->cancelTermination(-$id);
        }
    }
}
