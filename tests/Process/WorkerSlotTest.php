<?php

namespace EasySwoole\SyncInvoker\Tests\Process;

use EasySwoole\SyncInvoker\Process\WorkerSlot;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\TestCase;

final class WorkerSlotTest extends TestCase
{
    public function testOfflineAndBusySlotsCannotBeReserved(): void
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
        self::assertFalse($slot->isIdle());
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
        self::assertFalse($slot->isIdle());
        self::assertTrue($slot->cancel($token));
        // Fix the deadline between millisecond ticks to detect premature expiry.
        $tick = intdiv(hrtime(true), 1_000_000) + 100;
        $short = new Deadline(($tick + 0.25) / 1000);
        $token = $slot->reserve($short);
        self::assertSame(($tick + 1) * 1_000_000, WorkerSlot::expiresAt($token));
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

    public function testExpiredReservationIsAvailableWithoutClearingItFirst(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $old = $slot->reserve(Deadline::after(0.02));
        usleep(30000);
        self::assertTrue($slot->isIdle());
        self::assertTrue($slot->pendingDeadline()->isExpired());

        $next = $slot->reserve(Deadline::after(1));
        self::assertNotNull($next);
        self::assertFalse($slot->cancel($old));
        self::assertFalse($slot->accept($old));
        self::assertTrue($slot->accept($next));
    }

    public function testExpiredReservationIsRejectedEvenWithoutAReplacement(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $id = $slot->reserve(Deadline::after(0.02));
        usleep(30000);
        self::assertFalse($slot->accept($id));
        self::assertTrue($slot->isIdle());
    }

    public function testReservationsAndWatchedTasksShareASequenceAcrossRestarts(): void
    {
        $slot = new WorkerSlot('worker.sock');
        $slot->register(getmypid());
        $deadline = Deadline::after(1);
        self::assertTrue($slot->accept($slot->reserve($deadline)));
        $first = $slot->startTask($deadline);
        self::assertSame(2, $first);
        self::assertTrue($slot->finishTask($first));

        $slot->unregister();
        $slot->register(getmypid() + 1);
        self::assertTrue($slot->accept($slot->reserve($deadline)));
        $second = $slot->startTask($deadline);
        self::assertSame(4, $second);
        self::assertFalse($slot->finishTask($first));
        self::assertTrue($slot->finishTask($second));
    }
}
