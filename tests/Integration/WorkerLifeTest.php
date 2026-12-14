<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use EasySwoole\SyncInvoker\Support\Deadline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic\Long;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Process;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WorkerLifeTest extends TestCase
{
    private string $directory;
    private string $path;
    private WorkerRegistry $registry;
    private BlockingDriver $driver;
    private int $workerPid;
    private Watchdog $watchdog;
    private Config $config;
    /** @var array<int, true> */
    private array $children = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    private function startServer(int $workerNum = 1, int $maxExecuteNum = 0): void
    {
        $config = new Config([
            'tempDir' => $this->directory,
            'serverName' => 'Life',
            'workerNum' => $workerNum,
            'maxExecuteNum' => $maxExecuteNum,
        ]);
        $this->driver = new BlockingDriver();
        $config->setDriver($this->driver);
        $this->config = $config;
        $this->registry = WorkerRegistry::fromConfig($config);
        $slot = $this->registry->slot(0);
        $worker = new Worker($config, 0, $slot);
        $this->path = $slot->socketPath;
        $this->watchdog = new Watchdog($config, $this->registry);

        $this->workerPid = $this->startChild($worker->getProcess());
        $deadline = hrtime(true) + 2_000_000_000;
        while (!$slot->isIdle() && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame($this->workerPid, $slot->pid());
        self::assertFileExists($this->path);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $pid => $_) {
            Process::kill($pid, SIGKILL);
        }
        while ($this->children && ($exit = Process::wait()) !== false) {
            unset($this->children[$exit['pid']]);
        }
        foreach (glob($this->directory . '/*.sock') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    private function startChild(Process $process): int
    {
        $pid = $process->start();
        self::assertGreaterThan(1, $pid);
        $this->children[$pid] = true;
        return $pid;
    }

    private function assertExit(int $pid, int $signal = SIGKILL): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            $exit = Process::wait(false);
            if ($exit !== false) {
                unset($this->children[$exit['pid']]);
                self::assertSame($pid, $exit['pid']);
                self::assertSame($signal, $exit['signal']);
                self::assertSame(0, $exit['code']);
                return;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        self::fail("Process {$pid} did not exit");
    }

    private function client(float $timeout): Client
    {
        return new Client($this->registry, $timeout);
    }

    /** @return resource A fully sent request whose response has not yet been read. */
    private function enqueue(string $action, float $timeout = 3.0, bool $limited = false)
    {
        $deadline = Deadline::after($timeout);
        $token = $this->registry->slot(0)->reserve($deadline);
        self::assertNotNull($token);
        $command = new Command($action, [], $deadline->expireTime, $limited);
        $stream = stream_socket_client('unix://' . $this->path, $errno, $error, 1);
        self::assertIsResource($stream);
        stream_set_timeout($stream, 3);
        $packet = Protocol::encodeRequest($command, $token);
        self::assertSame(strlen($packet), fwrite($stream, $packet));
        return $stream;
    }

    private function responsePid($stream): int
    {
        $reply = Protocol::decodeResponse(substr(stream_get_contents($stream), Protocol::RESPONSE_HEADER_SIZE));
        fclose($stream);
        self::assertSame(ResponseStatus::Ok, $reply->status, $reply->msg);
        return $reply->result;
    }

    private function waitForBlockedWorker(): void
    {
        $deadline = hrtime(true) + 1_000_000_000;
        while (!$this->driver->started->get() && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame(1, $this->driver->started->get());
    }

    private function startWaitingCaller(): Long
    {
        $client = $this->client(3.0);
        $result = new Long();
        $this->startChild(new Process(static function () use ($client, $result): void {
            Coroutine::create(static function () use ($client, $result): void {
                $reply = $client->pid();
                $result->set($reply->result ?? -2);
            });
            // create() returned only after the caller yielded while trying to reserve.
            $result->cmpset(0, -1);
        }, false, 0, true));
        $deadline = hrtime(true) + 1_000_000_000;
        while ($result->get() === 0 && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame(-1, $result->get());
        return $result;
    }

    private function assertHandledBy(int $pid, Long $result): void
    {
        $deadline = hrtime(true) + 3_000_000_000;
        while ($result->get() === -1 && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame($pid, $result->get());
    }

    public function testSecondWorkerCanTakeAWaitingCallWhileFirstIsBusy(): void
    {
        $this->startServer(workerNum: 2);
        $first = $this->enqueue('hold');
        $this->waitForBlockedWorker();
        $queued = $this->startWaitingCaller();
        $second = new Worker($this->config, 1, $this->registry->slot(1));
        $pid = $this->startChild($second->getProcess());
        $this->assertHandledBy($pid, $queued);
        $rows = array_column($this->registry->workerInfo(), 'isAvailable', 'pId');
        self::assertSame(0, $rows[$this->workerPid]);
        $this->driver->release->set(1);
        self::assertSame($this->workerPid, $this->responsePid($first));
    }

    public static function exitScenarios(): array
    {
        return [
            'abrupt exit' => ['crash'],
            'watchdog' => ['watchdog'],
            'maxExecuteNum' => ['recycle'],
        ];
    }

    #[DataProvider('exitScenarios')]
    public function testWaitingCallerSurvivesWorkerExit(string $scenario): void
    {
        $this->startServer(maxExecuteNum: $scenario === 'recycle' ? 1 : 0);
        $limited = $scenario === 'watchdog';
        if ($limited) {
            $this->startChild($this->watchdog->getProcess());
        }
        $first = $this->enqueue('hold', $limited ? 0.4 : 3.0, $limited);
        $this->waitForBlockedWorker();
        $queued = $this->startWaitingCaller();
        if ($scenario === 'recycle') {
            $this->driver->release->set(1);
            self::assertSame($this->workerPid, $this->responsePid($first));
            $this->assertExit($this->workerPid, 0);
        } else {
            if ($scenario === 'crash') {
                self::assertTrue(Process::kill($this->workerPid, SIGKILL));
            }
            $this->assertExit($this->workerPid);
            fclose($first);
        }

        $replacement = new Worker($this->config, 0, $this->registry->slot(0));
        $newPid = $this->startChild($replacement->getProcess());
        self::assertNotSame($this->workerPid, $newPid);
        $this->assertHandledBy($newPid, $queued);
    }

    public function testPartialHeaderCannotHoldWorkerPastReservationAndExpireNextCall(): void
    {
        $this->startServer();
        $this->startChild($this->watchdog->getProcess());
        $slot = $this->registry->slot(0);
        $token = $slot->reserve(Deadline::after(2.0));
        self::assertNotNull($token);
        // A stalls after sending only five header bytes, late in its reservation.
        usleep(300000);
        $a = stream_socket_client('unix://' . $this->path, $errno, $error, 1);
        self::assertIsResource($a);
        self::assertSame(5, fwrite($a, substr(pack('NJ', 100, $token), 0, 5)));
        $b = $this->startWaitingCaller();
        $this->assertHandledBy($this->workerPid, $b);
        stream_set_timeout($a, 1);
        self::assertSame('', fread($a, 1));
        self::assertTrue(feof($a));
        fclose($a);
    }

    public function testWatchdogReclaimsReservationAfterCallerDiesBeforeConnecting(): void
    {
        $this->startServer();
        $this->startChild($this->watchdog->getProcess());
        $slot = $this->registry->slot(0);
        $caller = new Process(static function () use ($slot): void {
            $slot->reserve(Deadline::after(5.0));
            sleep(4);
        }, false, 0);
        $pid = $this->startChild($caller);
        $deadline = hrtime(true) + 1_000_000_000;
        while ($slot->isIdle() && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertFalse($slot->isIdle());
        self::assertSame(0, $this->registry->workerInfo()[0]['isAvailable']);
        self::assertTrue(Process::kill($pid, SIGKILL));
        $this->assertExit($pid);
        $reply = null;
        Coroutine\run(function () use (&$reply): void {
            $reply = $this->client(1.5)->pid();
        });
        self::assertSame($this->workerPid, $reply->result);
    }

    public function testWatchdogKillsExpiredTaskEvenIfCallerDied(): void
    {
        $this->startServer();
        $this->startChild($this->watchdog->getProcess());
        $client = $this->client(0.5)->limitWorkerLife();
        $caller = new Process(static function () use ($client): void {
            $client->hold();
        }, false, 0, true);
        $pid = $this->startChild($caller);
        $this->waitForBlockedWorker();
        self::assertTrue(Process::kill($pid, SIGKILL));
        $this->assertExit($pid);
        self::assertFalse($this->registry->slot(0)->isTerminating());
        $this->assertExit($this->workerPid);
        self::assertTrue($this->registry->slot(0)->isTerminating());
    }

    public function testClientOnlyDisconnectsAndReplacementWatchdogRetriesInterruptedClaim(): void
    {
        $this->startServer();
        // Simulate a gap between watchdog processes while the synchronous worker is blocked.
        $client = $this->client(0.2)->limitWorkerLife();
        $reply = null;
        Coroutine\run(static function () use ($client, &$reply): void {
            $reply = $client->hold();
        });
        self::assertSame(ResponseStatus::Timeout, $reply->status);
        self::assertSame(1, $this->driver->started->get());
        $slot = $this->registry->slot(0);
        $claim = $slot->claimExpiredTask(hrtime(true));
        self::assertNotNull($claim);
        self::assertSame($this->workerPid, $claim['pid']);
        self::assertTrue($this->registry->slot(0)->isTerminating());

        // The old watchdog claimed the task but did not send its signal.
        $this->startChild($this->watchdog->getProcess());
        $this->assertExit($this->workerPid);
    }

    public static function blockingStages(): array
    {
        return [
            'during Driver execution' => ['hold'],
            'during response serialization' => ['slowResponse'],
            'during result destruction' => ['slowCleanup'],
        ];
    }

    #[DataProvider('blockingStages')]
    public function testOnlyTimeoutOfRunningCallKillsTheChildProcess(string $action): void
    {
        $this->startServer();
        $this->startChild($this->watchdog->getProcess());
        $failure = null;
        Coroutine\run(function () use ($action, &$failure): void {
            try {
                $first = $this->client(3.0)->limitWorkerLife();
                $short = $this->client(0.2)->limitWorkerLife();
                $reply = new Channel(1);
                Coroutine::create(static fn () => $reply->push($first->hold()));

                $deadline = hrtime(true) + 1_000_000_000;
                while (!$this->driver->started->get() && hrtime(true) < $deadline) {
                    Coroutine::sleep(0.001);
                }
                self::assertSame(1, $this->driver->started->get());
                self::assertSame(ResponseStatus::Timeout, $short->hold()->status);
                $this->driver->release->set(1);
                self::assertSame($this->workerPid, $reply->pop(1.0)->result);

                $this->driver->release->set(0);
                self::assertSame(ResponseStatus::Timeout, $short->{$action}()->status);
                self::assertSame(2, $this->driver->started->get());
            } catch (\Throwable $error) {
                $failure = $error;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
        $this->assertExit($this->workerPid);
    }
}

final class BlockingDriver extends AbstractDriver
{
    public Long $started;
    public Long $release;

    public function __construct()
    {
        parent::__construct();
        $this->started = new Long();
        $this->release = new Long();
    }

    public function pid(): void
    {
        $this->response(getmypid());
    }

    public function slowResponse(): void
    {
        $this->response(new BlockingResult($this->started));
    }

    public function slowCleanup(): void
    {
        $this->response(new SlowCleanupResult($this->started));
    }

    public function hold(): void
    {
        $this->started->add(1);
        $deadline = hrtime(true) / 1e9 + 4;
        while (!$this->release->get() && hrtime(true) / 1e9 < $deadline) {
            usleep(1000);
        }
        $this->response(getmypid());
    }
}

final class BlockingResult
{
    public function __construct(private Long $started)
    {
    }

    public function __serialize(): array
    {
        $this->started->add(1);
        sleep(4);
        return [];
    }
}

final class SlowCleanupResult
{
    public function __construct(private Long $started)
    {
    }

    public function __serialize(): array
    {
        return [];
    }

    public function __destruct()
    {
        if (isset($this->started)) {
            $this->started->add(1);
            sleep(4);
        }
    }
}
