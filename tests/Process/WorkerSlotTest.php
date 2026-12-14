<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\WorkerSlot;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;

final class WorkerSlotTest extends TestCase
{
    public function testOfflineAndBusySlotsCannotBeReservedOrReclaimed(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $deadline = Deadline::after(3);
        self::assertNull($slot->reserve($deadline));
        $slot->register(getmypid());
        $id = $slot->reserve($deadline);
        self::assertNotNull($id);
        self::assertNull($slot->reserve($deadline));
        self::assertTrue($slot->accept($id));
        self::assertFalse($slot->cancel($id));
        $slot->reclaim(PHP_INT_MAX);
        self::assertNull($slot->reserve($deadline));
        $slot->offline();
        $slot->complete();
        self::assertFalse($slot->isIdle());
    }

    public function testLeaseExpiresAtEarlierOfDeliveryLimitAndCallDeadline(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $now = hrtime(true);
        $token = $slot->reserve(Deadline::after(10.0));
        $expires = WorkerSlot::expiresAt($token);
        self::assertGreaterThanOrEqual($now + 500_000_000, $expires);
        self::assertLessThanOrEqual(hrtime(true) + 501_000_000, $expires);
        $slot->reclaim($expires - 1);
        self::assertFalse($slot->isIdle());
        $slot->reclaim($expires);
        self::assertTrue($slot->isIdle());
        // Fix the deadline between millisecond ticks to detect premature expiry.
        $tick = intdiv(hrtime(true), 1_000_000) + 100;
        $short = new Deadline(($tick + 0.25) / 1000);
        $token = $slot->reserve($short);
        self::assertSame(($tick + 1) * 1_000_000, WorkerSlot::expiresAt($token));
        $slot->reclaim($short->nanoseconds() - 1);
        self::assertFalse($slot->isIdle());
        self::assertTrue($slot->cancel($token));
        self::assertNull($slot->reserve(Deadline::after(-0.1)));
    }

    public function testSameDeadlineCannotReviveOldTokenAfterCancellationOrRestart(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $deadline = Deadline::after(0.3);
        $first = $slot->reserve($deadline);
        self::assertTrue($slot->cancel($first));
        $second = $slot->reserve($deadline);
        $slot->unregister();
        $slot->register(getmypid());
        $third = $slot->reserve($deadline);
        self::assertNotSame($first, $second);
        self::assertNotSame($second, $third);
        self::assertFalse($slot->cancel($first));
        self::assertFalse($slot->accept($second));
        self::assertFalse($slot->accept(0));
        self::assertTrue($slot->accept($third));
        $slot->complete();
        self::assertTrue($slot->isIdle());
    }

    public function testExpiredReservationIsRejectedBeforeWatchdogScan(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $id = $slot->reserve(Deadline::after(0.02));
        usleep(30000);
        self::assertFalse($slot->accept($id));
        self::assertTrue($slot->isIdle());
    }
}
