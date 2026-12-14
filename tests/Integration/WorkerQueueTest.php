<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Client\Response;
use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Transport\UnixClient;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerPool;
use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Table;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WorkerQueueTest extends TestCase
{
    public function testBindFailureLeavesWorkerUnregistered(): void
    {
        $table = WorkerPool::createTable();
        $processConfig = new UnixProcessConfig();
        $processConfig->setSocketFile(sys_get_temp_dir() . '/si-missing-' . bin2hex(random_bytes(5)) . '/worker.sock');
        $worker = new Worker($processConfig);
        $failure = null;
        Coroutine\run(static function () use ($worker, $table, &$failure): void {
            try {
                $worker->run(['config' => new Config(), 'workerTable' => $table, 'workerIndex' => 0]);
            } catch (\Throwable $error) {
                $failure = $error;
            }
        });

        self::assertInstanceOf(\EasySwoole\Component\Process\Exception::class, $failure);
        self::assertStringContainsString('bind', $failure->getMessage());
        self::assertSame(0, $table->count());
    }

    public function testWorkerExecutesQueuedCallsSerially(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($path, $table, $driver, 3.0);
            $second = $this->enqueueRecord($path, hrtime(true) / 1e9 + 3.0, 'second');

            self::assertSame(0, $table->get('0', 'isAvailable'));
            self::assertSame(['hold started'], $driver->events);

            $driver->release->push(true);
            self::assertEquals(new Response(ResponseStatus::Ok, 'held'), $firstReply->pop(2.0));
            $reply = $second->recv(2.0);
            self::assertIsString($reply);
            self::assertSame('second', unserialize(Protocol::unpack($reply)));
            self::assertSame(['hold started', 'hold finished', 'second'], $driver->events);
            self::assertSame(1, $table->get('0', 'isAvailable'));
        });
    }

    public function testWorkerSkipsRequestThatExpiredInQueue(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($path, $table, $driver, 3.0);
            $expireTime = hrtime(true) / 1e9 + 0.15;
            $queued = $this->enqueueRecord($path, $expireTime, 'expired');
            while (($remaining = $expireTime - hrtime(true) / 1e9) > 0) {
                Coroutine::sleep($remaining);
            }

            $driver->release->push(true);
            self::assertEquals(new Response(ResponseStatus::Ok, 'held'), $firstReply->pop(2.0));
            $reply = $queued->recv(2.0);
            self::assertTrue($reply === '' || $reply === false);

            $client = new Client([0 => $path], $table, 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $client->record('probe'));
            self::assertSame(['hold started', 'hold finished', 'probe'], $driver->events);
        });
    }

    public function testClientTimeoutLeavesRunningTaskAndWorkerAlone(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver): void {
            $firstReply = $this->startHoldingCall($path, $table, $driver, 0.15);
            $response = $firstReply->pop(2.0);
            self::assertInstanceOf(Response::class, $response);
            self::assertSame(ResponseStatus::Timeout, $response->status);
            self::assertSame(0, $table->get('0', 'isAvailable'));
            self::assertSame(['hold started'], $driver->events);

            $driver->release->push(true);
            $client = new Client([0 => $path], $table, 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $client->record('probe'));
            self::assertSame(['hold started', 'hold finished', 'probe'], $driver->events);
        });
    }

    public function testWaitingForReplyUsesBudgetLeftAfterSerializingRequest(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver): void {
            $client = new Client([0 => $path], $table, 0.6);
            $start = hrtime(true);
            $response = $client->hold(new SlowRequestArgument());
            $elapsed = (hrtime(true) - $start) / 1e9;

            self::assertSame(ResponseStatus::Timeout, $response->status);
            self::assertSame(['hold started'], $driver->events);
            self::assertLessThan(0.85, $elapsed);

            $driver->release->push(true);
            $probe = new Client([0 => $path], $table, 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, 'probe'), $probe->record('probe'));
        });
    }

    public function testResponseDistinguishesBusinessValuesFromConnectionFailure(): void
    {
        $this->withWorker(function (string $path, Table $table): void {
            $client = new Client([0 => $path], $table, 2.0);
            self::assertEquals(new Response(ResponseStatus::Ok, null), $client->returnValue(null));
            self::assertEquals(new Response(ResponseStatus::Ok, false), $client->returnValue(false));

            $unreachableClient = new Client([0 => $path . '.missing'], $table, 2.0);
            $failure = $unreachableClient->returnValue(null);
            self::assertSame(ResponseStatus::TransportError, $failure->status);
            self::assertNull($failure->result);
            self::assertStringContainsString('connect', $failure->msg);
        });
    }

    public function testCodecFailuresReturnTransportErrorsAndLeaveWorkerUsable(): void
    {
        $this->withWorker(function (string $path, Table $table): void {
            $client = new Client([$path], $table, 3.0);
            $failures = [
                $client->returnValue(static fn () => null),
                $client->returnValue(new UnreadableValue()),
                $client->unencodableResult(),
                $client->unreadableResult(),
            ];
            foreach ($failures as $failure) {
                self::assertSame(ResponseStatus::TransportError, $failure->status);
                self::assertNotSame('', $failure->msg);
            }
            self::assertSame('ok', $client->returnValue('ok')->result);
        });
    }

    public function testWorkerAcceptsContinuouslyArrivingBodyBeyondOneSecond(): void
    {
        $this->withWorker(function (string $path): void {
            $command = new Command();
            $command->setAction('record');
            $command->setArg(['slow transfer']);
            $command->setExpireTime(hrtime(true) / 1e9 + 4.0);
            $packet = Protocol::pack(serialize($command));
            $client = new UnixClient($path, 3.0);
            self::assertSame(10, $client->send(substr($packet, 0, 10)));
            Coroutine::sleep(0.6);
            self::assertSame(10, $client->send(substr($packet, 10, 10)));
            Coroutine::sleep(0.6);
            self::assertSame(strlen($packet) - 20, $client->send(substr($packet, 20)));
            self::assertSame(Protocol::pack(serialize('slow transfer')), $client->recv(1.0));
        });
    }

    public function testStalledPacketReleasesWorkerForQueuedRequest(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver): void {
            $stalled = new UnixClient($path, 2.0);
            self::assertSame(5, $stalled->send(pack('N', 100) . 'x'));
            $probe = new Client([$path], $table, 3.0);
            self::assertSame('next', $probe->record('next')->result);
            self::assertSame(['next'], $driver->events);
            self::assertFalse($stalled->recv(0.1));
        });
    }

    public function testLargeRequestAndResponseCanRoundTrip(): void
    {
        $this->withWorker(function (string $path, Table $table): void {
            $client = new Client([0 => $path], $table, 5.0);
            $value = str_repeat("abc\0", 1024 * 1024);

            $reply = $client->returnValue($value);

            self::assertSame(ResponseStatus::Ok, $reply->status);
            self::assertSame($value, $reply->result);
        });
    }

    public function testLimitedCallsReuseTheSlotAndShutdownClearsIt(): void
    {
        $registry = null;
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver, TaskRegistry $tasks) use (&$registry): void {
            $registry = $tasks;
            $client = (new Client([$path], $table, 2.0, $tasks))->limitWorkerLife();
            self::assertSame(ResponseStatus::TransportError, $client->unencodableResult()->status);
            for ($i = 0; $i < 10; ++$i) {
                self::assertSame($i, $client->returnValue($i)->result);
            }

            // Leave a registration behind to exercise the worker's shutdown path.
            self::assertTrue($tasks->start(0, $tasks->nextId(), Deadline::after(1.0)));
        });

        $next = $registry->nextId();
        self::assertTrue($registry->start(0, $next, Deadline::after(1.0)));
        self::assertTrue($registry->finish(0, $next));
    }

    public function testAsyncWorkerRejectsLifeLimitBeforeExecutingDriver(): void
    {
        $this->withWorker(function (string $path, Table $table, QueueDriver $driver, TaskRegistry $tasks): void {
            $client = new Client([0 => $path], $table, 2.0, $tasks);
            $reply = $client->limitWorkerLife()->record('rejected');
            self::assertSame(ResponseStatus::TransportError, $reply->status);
            self::assertStringContainsString('asyncAccept=false', $reply->msg);
            self::assertSame([], $driver->events);
            self::assertSame('normal', $client->record('normal')->result);
        }, asyncAccept: true);
    }

    private function withWorker(callable $test, bool $asyncAccept = false): void
    {
        $directory = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($directory, 0700));
        $path = $directory . '/worker.sock';
        $failure = null;
        try {
            Coroutine\run(static function () use ($path, $test, $asyncAccept, &$failure): void {
                $driver = new QueueDriver();
                $config = new Config();
                $config->setDriver($driver);
                $table = WorkerPool::createTable();

                $processConfig = new UnixProcessConfig();
                $processConfig->setSocketFile($path);
                $processConfig->setAsyncCallback($asyncAccept);
                $tasks = new TaskRegistry(1);
                $worker = new class($processConfig) extends Worker {
                    public function getPid(): ?int
                    {
                        return getmypid();
                    }

                    public function stop(): void
                    {
                        $this->onShutDown();
                    }
                };
                Coroutine::create(static function () use ($worker, $config, $table, $tasks, &$failure): void {
                    try {
                        $worker->run([
                            'config' => $config,
                            'workerIndex' => 0,
                            'workerTable' => $table,
                            'tasks' => $tasks,
                        ]);
                    } catch (\Throwable $throwable) {
                        $failure = $throwable;
                    }
                });

                try {
                    $deadline = hrtime(true) / 1e9 + 2.0;
                    while ($failure === null && !$table->exists('0') && hrtime(true) / 1e9 < $deadline) {
                        Coroutine::sleep(0.001);
                    }
                    if ($failure === null) {
                        self::assertSame(getmypid(), $table->get('0', 'pId'));
                        self::assertFileExists($path);
                        $test($path, $table, $driver, $tasks);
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

    private function startHoldingCall(string $path, Table $table, QueueDriver $driver, float $timeout): Channel
    {
        $reply = new Channel(1);
        $client = new Client([0 => $path], $table, $timeout);
        Coroutine::create(static fn () => $reply->push($client->hold()));
        self::assertTrue($driver->started->pop(2.0));
        return $reply;
    }

    private function enqueueRecord(string $path, float $expireTime, string $value): UnixClient
    {
        $command = new Command();
        $command->setAction('record');
        $command->setArg([$value]);
        $command->setExpireTime($expireTime);

        $client = new UnixClient($path, 2.0);
        $packet = Protocol::pack(serialize($command));
        self::assertSame(strlen($packet), $client->send($packet, 2.0));
        return $client;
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
