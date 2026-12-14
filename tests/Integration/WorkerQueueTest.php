<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Client\Response;
use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\PacketReader;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WorkerQueueTest extends TestCase
{
    public function testWorkerExecutesQueuedCallsSerially(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($registry, $driver, 3.0);
            $second = new Channel(1);
            Coroutine::create(static fn () => $second->push((new Client($registry, timeout: 3.0))->record('second')));

            self::assertFalse($registry->slot(0)->isIdle());
            self::assertSame(['hold started'], $driver->events);

            $driver->release->push(true);
            self::assertEquals(new Response(ResponseStatus::Ok, 'held'), $firstReply->pop(2.0));
            self::assertEquals(new Response(ResponseStatus::Ok, 'second'), $second->pop(2.0));
            self::assertSame(['hold started', 'hold finished', 'second'], $driver->events);
            self::assertTrue($registry->slot(0)->isIdle());
        });
    }

    public function testCanceledWaiterNeverDispatchesWhenWorkerBecomesIdle(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $slot = $registry->slot(0);
            $token = $slot->reserve(Deadline::after(2.0));
            $client = new Client($registry, 1.0);
            $replies = new Channel(1);
            $cid = Coroutine::create(static fn () => $replies->push($client->record('canceled')));
            self::assertTrue(Coroutine::cancel($cid));
            self::assertTrue($slot->cancel($token));
            $reply = $replies->pop(1);
            self::assertSame(ResponseStatus::TransportError, $reply->status);
            self::assertStringContainsString('canceled', $reply->msg);
            self::assertSame('next', $client->record('next')->result);
            self::assertSame(['next'], $driver->events);
        });
    }

    public function testCanceledSerializerReleasesReservationWithoutSending(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $client = new Client($registry, 1.0);
            $replies = new Channel(1);
            $cid = Coroutine::create(static fn () => $replies->push(
                $client->record('canceled', new SlowRequestArgument())
            ));
            self::assertFalse($registry->slot(0)->isIdle());
            self::assertTrue(Coroutine::cancel($cid));
            $reply = $replies->pop(1);
            self::assertSame(ResponseStatus::TransportError, $reply->status);
            self::assertStringContainsString('canceled', $reply->msg);
            self::assertTrue($registry->slot(0)->isIdle());
            self::assertSame([], $driver->events);
        });
    }

    public function testCancelAfterDeliveryLeavesTheRunningWorkerAlone(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $client = new Client($registry, 2.0);
            $replies = new Channel(1);
            $cid = Coroutine::create(static fn () => $replies->push($client->hold()));
            self::assertTrue($driver->started->pop(1));
            self::assertTrue(Coroutine::cancel($cid));
            self::assertSame(ResponseStatus::TransportError, $replies->pop(1)->status);
            self::assertFalse($registry->slot(0)->isIdle());
            $driver->release->push(true);
            self::assertSame('next', $client->record('next')->result);
            self::assertSame(['hold started', 'hold finished', 'next'], $driver->events);
        });
    }

    public function testShortBudgetRetriesBeforeTheNormalPollingInterval(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $slot = $registry->slot(0);
            $token = $slot->reserve(Deadline::after(1));
            Coroutine::create(static function () use ($slot, $token): void {
                Coroutine::sleep(0.005);
                $slot->cancel($token);
            });
            $reply = (new Client($registry, 0.045))->record('short');
            self::assertSame(ResponseStatus::Ok, $reply->status, $reply->msg);
            self::assertSame(['short'], $driver->events);
        });
    }

    public function testBusyWorkerWithSubMillisecondBudgetDoesNotStartATimer(): void
    {
        $registry = new WorkerRegistry(['offline.sock']);
        $response = null;
        Coroutine\run(static function () use ($registry, &$response): void {
            $response = (new Client($registry, 0.0009))->record('expired');
        });
        self::assertSame(ResponseStatus::Timeout, $response->status);
    }

    public function testWorkerSkipsRequestThatExpiredInQueue(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($registry, $driver, 3.0);
            $queued = (new Client($registry, timeout: 0.15))->record('expired');
            self::assertSame(ResponseStatus::Timeout, $queued->status);
            self::assertFalse($registry->slot(0)->isIdle());
            $driver->release->push(true);
            self::assertEquals(new Response(ResponseStatus::Ok, 'held'), $firstReply->pop(2.0));
            $client = new Client($registry, timeout: 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $client->record('probe'));
            self::assertSame(['hold started', 'hold finished', 'probe'], $driver->events);
        });
    }

    public function testClientTimeoutLeavesRunningTaskAndWorkerAlone(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($registry, $driver, 0.15);
            $response = $firstReply->pop(2.0);
            self::assertInstanceOf(Response::class, $response);
            self::assertSame(ResponseStatus::Timeout, $response->status);
            self::assertFalse($registry->slot(0)->isIdle());
            self::assertSame(['hold started'], $driver->events);

            $driver->release->push(true);
            $client = new Client($registry, timeout: 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $client->record('probe'));
            self::assertSame(['hold started', 'hold finished', 'probe'], $driver->events);
        });
    }

    public function testWaitingForReplyUsesBudgetLeftAfterSerializingRequest(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $client = new Client($registry, timeout: 0.6);
            $start = hrtime(true);
            $response = $client->hold(new SlowRequestArgument());
            $elapsed = (hrtime(true) - $start) / 1e9;

            self::assertSame(ResponseStatus::Timeout, $response->status);
            self::assertSame(['hold started'], $driver->events);
            self::assertLessThan(0.85, $elapsed);

            $driver->release->push(true);
            $probe = new Client($registry, timeout: 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $probe->record('probe'));
        });
    }

    public function testNullAndFalseAreSuccessfulBusinessResults(): void
    {
        $this->withWorker(function (WorkerRegistry $registry): void {
            $client = new Client($registry, 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, null), $client->returnValue(null));
            self::assertEquals(new Response(ResponseStatus::Ok, false), $client->returnValue(false));
        });
    }

    public function testConnectFailureImmediatelyReleasesTheReservation(): void
    {
        $path = '/tmp/si-' . bin2hex(random_bytes(6)) . '.sock';
        $registry = new WorkerRegistry([$path]);
        $registry->slot(0)->register(getmypid());
        $client = new Client($registry, 1.0);
        $reply = null;
        Coroutine\run(static function () use ($client, &$reply): void {
            $reply = $client->record('unreachable');
        });
        self::assertSame(ResponseStatus::TransportError, $reply->status);
        self::assertNull($reply->result);
        self::assertStringContainsString('Could not connect', $reply->msg);
        self::assertTrue($registry->slot(0)->isIdle());
    }

    public function testCodecFailuresReturnTransportErrorsAndLeaveWorkerUsable(): void
    {
        $this->withWorker(function (WorkerRegistry $registry): void {
            $client = new Client($registry, timeout: 3.0);
            $failures = [
                $client->returnValue(static fn () => null),
                $client->returnValue(new UnreadableValue()),
                $client->unencodableResult(),
                $client->unreadableResult(),
            ];
            self::assertSame('Worker could not decode request', $failures[1]->msg);
            foreach ($failures as $failure) {
                self::assertSame(ResponseStatus::TransportError, $failure->status);
                self::assertNotSame('', $failure->msg);
            }
            self::assertSame('ok', $client->returnValue('ok')->result);
        });
    }

    public function testDelayedRequestCannotConsumeOrReleaseNextReservation(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $slot = $registry->slot(0);
            $deadline = Deadline::after(3.0);
            $old = $slot->reserve($deadline);
            $slot->reclaim(PHP_INT_MAX);
            $next = $slot->reserve($deadline);
            self::assertNotNull($next);
            $late = $this->enqueueRecord($slot->socketPath, $deadline->expireTime, 'late', $old);
            self::assertFalse(PacketReader::readResponse($late, Deadline::after(1.0)));
            self::assertFalse($slot->isIdle());
            $valid = $this->enqueueRecord($slot->socketPath, $deadline->expireTime, 'valid', $next);
            self::assertSame('valid', Protocol::decodeResponse(PacketReader::readResponse($valid, Deadline::after(1.0)))->result);
            self::assertSame(['valid'], $driver->events);
        });
    }

    public function testWrongReservationIsRejectedBeforeDeserializingArguments(): void
    {
        $this->withWorker(function (WorkerRegistry $registry): void {
            $slot = $registry->slot(0);
            $deadline = Deadline::after(2.0);
            $token = $slot->reserve($deadline);
            $command = new Command('record', [new DecodeProbe()], $deadline->expireTime);
            $packet = Protocol::encodeRequest($command, $token + 1);
            $socket = $this->connect($slot->socketPath);
            self::assertSame(strlen($packet), $socket->sendAll($packet, 1));
            self::assertFalse(PacketReader::readResponse($socket, $deadline));
            self::assertFalse(DecodeProbe::$decoded);
            self::assertTrue($slot->cancel($token));
        });
    }

    public function testExpiredCommandDoesNotExecuteEvenWithAValidReservation(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $slot = $registry->slot(0);
            $token = $slot->reserve(Deadline::after(1.0));
            $expired = $this->enqueueRecord($slot->socketPath, 1.0, 'expired', $token);
            self::assertFalse(PacketReader::readResponse($expired, Deadline::after(1.0)));
            self::assertTrue($slot->isIdle());
            self::assertSame([], $driver->events);
        });
    }

    public function testStalledBodyIsBusyUntilTheOriginalDeliveryDeadline(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $slot = $registry->slot(0);
            $token = $slot->reserve(Deadline::after(3));
            $stalled = $this->connect($slot->socketPath);
            $partial = pack('NJ', 100, $token) . 'x';
            self::assertSame(strlen($partial), $stalled->sendAll($partial, 1.0));
            Coroutine::sleep(0.03);
            $slot->reclaim(PHP_INT_MAX);
            self::assertFalse($slot->isIdle());
            self::assertFalse($slot->cancel($token));
            self::assertSame('next', (new Client($registry, 2.0))->record('next')->result);
            self::assertSame(['next'], $driver->events);
            self::assertFalse(PacketReader::readResponse($stalled, Deadline::after(0.1)));
        });
    }

    public function testSlowDecodeKeepsWorkerBusyPastReservationExpiry(): void
    {
        $this->withWorker(function (WorkerRegistry $registry, QueueDriver $driver): void {
            $client = new Client($registry, 3);
            $reply = new Channel(1);
            Coroutine::create(static fn () => $reply->push($client->record('first', new SlowDecode())));
            Coroutine::sleep(0.55);
            $slot = $registry->slot(0);
            $slot->reclaim(hrtime(true));
            self::assertFalse($slot->isIdle());
            self::assertSame('next', $client->record('next')->result);
            self::assertSame('first', $reply->pop(1)->result);
            self::assertSame(['first', 'next'], $driver->events);
        });
    }

    public function testLargeRequestAndResponseCanRoundTrip(): void
    {
        $this->withWorker(function (WorkerRegistry $registry): void {
            $client = new Client($registry, timeout: 5.0);
            $value = str_repeat("abc\0", 1024 * 1024);

            $reply = $client->returnValue($value);

            self::assertSame(ResponseStatus::Ok, $reply->status);
            self::assertSame($value, $reply->result);
        });
    }

    public function testLimitedCallsReuseTheSlotAndShutdownClearsIt(): void
    {
        $registry = null;
        $this->withWorker(function (WorkerRegistry $tasks) use (&$registry): void {
            $registry = $tasks;
            $client = (new Client($registry, timeout: 2.0))->limitWorkerLife();
            self::assertSame(ResponseStatus::TransportError, $client->unencodableResult()->status);
            for ($i = 0; $i < 10; ++$i) {
                self::assertSame($i, $client->returnValue($i)->result);
            }

            // Leave a registration behind to exercise the worker's shutdown path.
            self::assertGreaterThan(0, $tasks->slot(0)->startTask(Deadline::after(1.0)));
        });

        $next = $registry->slot(0)->startTask(Deadline::after(1.0));
        self::assertTrue($registry->slot(0)->finishTask($next));
    }

    private function withWorker(callable $test): void
    {
        $directory = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($directory, 0700));
        $path = $directory . '/worker.sock';
        $failure = null;
        try {
            Coroutine\run(static function () use ($path, $test, &$failure): void {
                $driver = new QueueDriver();
                $config = new Config();
                $config->setDriver($driver);
                $tasks = new WorkerRegistry([$path]);
                $worker = new class($config, 0, $tasks->slot(0)) extends Worker {
                    public function stop(): void
                    {
                        $this->onShutDown();
                    }
                };
                Coroutine::create(static function () use ($worker, &$failure): void {
                    try {
                        $worker->run($worker->getArg());
                    } catch (\Throwable $throwable) {
                        $failure = $throwable;
                    }
                });

                try {
                    $deadline = hrtime(true) / 1e9 + 2.0;
                    while ($failure === null && !$tasks->slot(0)->isIdle() && hrtime(true) / 1e9 < $deadline) {
                        Coroutine::sleep(0.001);
                    }
                    if ($failure === null) {
                        self::assertSame(getmypid(), $tasks->slot(0)->pid());
                        self::assertFileExists($path);
                        $test($tasks, $driver);
                    }
                } catch (\Throwable $throwable) {
                    $failure = $throwable;
                } finally {
                    $driver->release->close();
                    $worker->stop();
                }
            });
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    private function startHoldingCall(WorkerRegistry $registry, QueueDriver $driver, float $timeout): Channel
    {
        $reply = new Channel(1);
        $client = new Client($registry, timeout: $timeout);
        Coroutine::create(static fn () => $reply->push($client->hold()));
        self::assertTrue($driver->started->pop(2.0));
        return $reply;
    }

    private function connect(string $path): Socket
    {
        $socket = new Socket(AF_UNIX, SOCK_STREAM, 0);
        self::assertTrue($socket->connect($path, 0, 1.0));
        return $socket;
    }

    private function enqueueRecord(string $path, float $expireTime, string $value, int $token): Socket
    {
        $client = $this->connect($path);
        $packet = Protocol::encodeRequest(new Command('record', [$value], $expireTime), $token);
        self::assertSame(strlen($packet), $client->sendAll($packet, 2.0));
        return $client;
    }
}

final class DecodeProbe
{
    public static bool $decoded = false;

    public function __unserialize(array $data): void
    {
        self::$decoded = true;
    }
}

final class SlowDecode
{
    public function __unserialize(array $data): void
    {
        Coroutine::sleep(0.8);
    }
}

final class SlowRequestArgument
{
    public function __serialize(): array
    {
        Coroutine::sleep(0.4);
        return [];
    }
}

final class QueueDriver extends AbstractDriver
{
    public array $events = [];
    public Channel $started;
    public Channel $release;

    public function __construct()
    {
        parent::__construct();
        $this->started = new Channel(1);
        $this->release = new Channel(1);
    }

    public function hold(): void
    {
        $this->events[] = 'hold started';
        $this->started->push(true);
        $this->release->pop(3.0);
        $this->events[] = 'hold finished';
        $this->response('held');
    }

    public function unencodableResult(): void
    {
        $this->response(static fn () => null);
    }

    public function unreadableResult(): void
    {
        $this->response(new UnreadableValue());
    }

    public function returnValue(mixed $value): void
    {
        $this->response($value);
    }

    public function record(string $value): void
    {
        $this->events[] = $value;
        $this->response($value);
    }
}

final class UnreadableValue
{
    public function __unserialize(array $data): void
    {
        throw new \RuntimeException('Cannot deserialize value');
    }
}
