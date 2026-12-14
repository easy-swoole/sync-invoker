<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\SyncInvoker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic\Long;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Process;
use Swoole\Table;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WorkerLifeTest extends TestCase
{
    private string $directory;
    private string $path;
    private Table $table;
    private TaskRegistry $tasks;
    private BlockingDriver $driver;
    private int $workerPid;
    private Watchdog $watchdog;
    /** @var array<int, true> */
    private array $children = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($this->directory, 0700));
        $config = new Config(['tempDir' => $this->directory, 'serverName' => 'Life', 'workerNum' => 1]);
        $this->driver = new BlockingDriver();
        $config->setDriver($this->driver);
        [$worker] = (new SyncInvoker($config))->__generateWorkerProcess();
        $this->path = $worker->getConfig()->getSocketFile();
        $this->table = $worker->getArg()['workerTable'];
        $this->tasks = $worker->getArg()['tasks'];
        $this->watchdog = new Watchdog($config, $this->table, $this->tasks);

        $this->workerPid = $this->startChild($worker->getProcess());
        $deadline = hrtime(true) + 2_000_000_000;
        while (!$this->table->exists('0') && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame($this->workerPid, $this->table->get('0', 'pId'));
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
        if (file_exists($this->path)) {
            unlink($this->path);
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

    private function assertKilled(int $pid): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            $exit = Process::wait(false);
            if ($exit !== false) {
                unset($this->children[$exit['pid']]);
                self::assertSame($pid, $exit['pid']);
                self::assertSame(SIGKILL, $exit['signal']);
                return;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        self::fail("Process {$pid} did not exit");
    }

    private function client(float $timeout): Client
    {
        return new Client([$this->path], $this->table, $timeout, $this->tasks);
    }

    public function testWatchdogKillsExpiredTaskEvenIfCallerDied(): void
    {
        $this->startChild($this->watchdog->getProcess());
        $client = $this->client(0.5)->limitWorkerLife();
        $caller = new Process(static function () use ($client): void {
            $client->hold();
        }, false, 0, true);
        $pid = $this->startChild($caller);
        $deadline = hrtime(true) + 1_000_000_000;
        while (!$this->driver->started->get() && hrtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertSame(1, $this->driver->started->get());
        self::assertTrue(Process::kill($pid, SIGKILL));
        $this->assertKilled($pid);
        self::assertFalse($this->tasks->isTerminating(0));
        $this->assertKilled($this->workerPid);
        self::assertTrue($this->tasks->isTerminating(0));
    }

    public function testClientOnlyDisconnectsAndReplacementWatchdogRetriesInterruptedClaim(): void
    {
        // Simulate a gap between watchdog processes while the synchronous worker is blocked.
        $client = $this->client(0.2)->limitWorkerLife();
        $reply = null;
        Coroutine\run(static function () use ($client, &$reply): void {
            $reply = $client->hold();
        });
        self::assertSame(ResponseStatus::Timeout, $reply->status);
        self::assertSame(1, $this->driver->started->get());
        $expired = iterator_to_array($this->tasks->expired(hrtime(true)));
        self::assertArrayHasKey(0, $expired);
        self::assertSame($this->workerPid, $this->tasks->claimTimeout(0, $expired[0], $this->table));
        self::assertTrue($this->tasks->isTerminating(0));

        // The old watchdog claimed the task but did not send its signal.
        $this->startChild($this->watchdog->getProcess());
        $this->assertKilled($this->workerPid);
    }

    public static function blockingStages(): array
    {
        return [
            'during Driver execution' => ['hold'],
            'during response serialization' => ['slowResponse'],
        ];
    }

    #[DataProvider('blockingStages')]
    public function testOnlyTimeoutOfRunningCallKillsTheChildProcess(string $action): void
    {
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
        $this->assertKilled($this->workerPid);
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

    public function slowResponse(): void
    {
        $this->response(new BlockingResult($this->started));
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
