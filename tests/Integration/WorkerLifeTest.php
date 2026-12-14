<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\SyncInvoker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic\Long;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Process;

final class WorkerLifeTest extends TestCase
{
    public static function blockingStages(): array
    {
        return [
            'during Driver execution' => ['hold'],
            'during response serialization' => ['slowResponse'],
        ];
    }

    #[DataProvider('blockingStages')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyTimeoutOfRunningCallKillsTheChildProcess(string $action): void
    {
        $directory = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5));
        $config = new Config();
        $config->setTempDir($directory);
        $config->setServerName('Life');
        $config->setWorkerNum(1);
        $driver = new BlockingDriver();
        $config->setDriver($driver);
        [$worker] = (new SyncInvoker($config))->__generateWorkerProcess();
        $path = $worker->getConfig()->getSocketFile();
        $args = $worker->getArg();
        $table = $args['workerTable'];
        $tasks = $args['tasks'];
        self::assertTrue(mkdir($directory, 0700));
        $pid = $worker->getProcess()->start();
        $exit = false;
        try {
            self::assertGreaterThan(1, $pid);
            $deadline = hrtime(true) / 1e9 + 2;
            while (!$table->exists('0') && hrtime(true) / 1e9 < $deadline) {
                usleep(1000);
            }
            self::assertSame($pid, $table->get('0', 'pId'));
            self::assertFileExists($path);
            $failure = null;
            Coroutine\run(static function () use ($path, $table, $tasks, $driver, $pid, $action, &$failure): void {
                try {
                    $first = (new Client([$path], $table, 3.0, $tasks))->limitWorkerLife();
                    $short = (new Client([$path], $table, 0.2, $tasks))->limitWorkerLife();
                    $reply = new Channel(1);
                    Coroutine::create(static fn () => $reply->push($first->hold()));

                    $deadline = hrtime(true) / 1e9 + 1;
                    while (!$driver->started->get() && hrtime(true) / 1e9 < $deadline) {
                        Coroutine::sleep(0.001);
                    }
                    self::assertSame(1, $driver->started->get());
                    self::assertSame(ResponseStatus::Timeout, $short->hold()->status);
                    $driver->release->set(1);
                    self::assertSame($pid, $reply->pop(1.0)->result);

                    $driver->release->set(0);
                    self::assertSame(ResponseStatus::Timeout, $short->{$action}()->status);
                    self::assertSame(2, $driver->started->get());
                } catch (\Throwable $error) {
                    $failure = $error;
                }
            });
            if ($failure !== null) {
                throw $failure;
            }
            $deadline = hrtime(true) / 1e9 + 2;
            do {
                $exit = Process::wait(false);
                if ($exit !== false) {
                    break;
                }
                usleep(1000);
            } while (hrtime(true) / 1e9 < $deadline);
            self::assertNotFalse($exit);
            self::assertSame($pid, $exit['pid']);
            self::assertSame(SIGKILL, $exit['signal']);
        } finally {
            if ($pid > 1 && $exit === false && Process::wait(false) === false) {
                Process::kill($pid, SIGKILL);
                Process::wait();
            }
            if (file_exists($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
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
