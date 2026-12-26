<?php

namespace EasySwoole\SyncInvoker\Tests;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\SyncInvoker;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Swoole\Server;

final class SyncInvokerTest extends TestCase
{
    public function testInvokeHasFifteenSecondNonNullableDefault(): void
    {
        $parameter = (new ReflectionMethod(SyncInvoker::class, 'invoke'))->getParameters()[0];

        self::assertFalse($parameter->allowsNull());
        self::assertSame(15.0, $parameter->getDefaultValue());
    }

    public function testMissingDriverFailsBeforeAnyProcessesAreAdded(): void
    {
        $registry = new ProcessRegistry();
        $invoker = new SyncInvoker();
        try {
            $invoker->attachRegistry($registry);
            self::fail('Expected a missing driver to prevent registration');
        } catch (\LogicException $error) {
            self::assertStringContainsString('setDriver', $error->getMessage());
        }
        self::assertSame([], $registry->getProcessList());
    }

    public function testLongerWorkerIndexCannotLeavePartialDefinitions(): void
    {
        // IDs for 0 through 9 fit in 63 bytes. Worker 10 is one byte too long.
        $config = new Config([
            'serverName' => str_repeat('A', 42),
            'workerNum' => 11,
            'tempDir' => '/tmp',
            'driver' => new class extends AbstractDriver {},
        ]);
        $registry = new ProcessRegistry();
        $invoker = new SyncInvoker($config);
        try {
            $invoker->attachRegistry($registry);
            self::fail('Expected an invalid process ID');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('processId', $error->getMessage());
        }
        self::assertSame([], $registry->getProcessList());
        $this->expectException(Exception::class);
        $invoker->invoke();
    }

    public function testDuplicateProcessIdsDoNotEnableTheSecondInvoker(): void
    {
        $registry = new ProcessRegistry();
        $config = new Config(['workerNum' => 1]);
        $config->setDriver(new class extends AbstractDriver {});
        (new SyncInvoker($config))->attachRegistry($registry);
        $first = $registry->getProcessList();
        $second = new SyncInvoker($config);
        try {
            $second->attachRegistry($registry);
            self::fail('Expected a duplicate process ID to prevent registration');
        } catch (\LogicException $error) {
            self::assertStringContainsString('EasySwoole.SyncInvoker.Worker.0', $error->getMessage());
        }
        self::assertSame($first, $registry->getProcessList());
        self::assertSame([], $second->workerInfo());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('attachRegistry()');
        $second->invoke();
    }

    public function testInvokerCannotAttachToAnotherRegistry(): void
    {
        $invoker = new SyncInvoker();
        $invoker->getConfig()->setDriver(new class extends AbstractDriver {});
        $invoker->attachRegistry(new ProcessRegistry());
        $other = new ProcessRegistry();
        try {
            $invoker->attachRegistry($other);
            self::fail('Expected a second registration to fail');
        } catch (Exception $error) {
            self::assertStringContainsString('already attached', $error->getMessage());
        }
        self::assertSame([], $other->getProcessList());
    }

    public function testCallerCanAddMoreProcessesBeforeAttachingRegistryToServer(): void
    {
        $config = new Config(['serverName' => 'Demo', 'workerNum' => 2]);
        $config->setDriver(new class extends AbstractDriver {});
        $invoker = new SyncInvoker($config);
        $registry = new ProcessRegistry();
        $invoker->attachRegistry($registry);
        self::assertSame([
            'Demo.SyncInvoker.Worker.0',
            'Demo.SyncInvoker.Worker.1',
            'Demo.SyncInvoker.Watchdog',
        ], array_keys($registry->getProcessList()));
        $worker = $registry->getProcess('Demo.SyncInvoker.Worker.1');
        self::assertInstanceOf(Worker::class, $worker);
        self::assertTrue((new ReflectionMethod($worker, 'run'))->isProtected());
        self::assertTrue((new ReflectionMethod($worker, 'onAccept'))->isProtected());
        self::assertFalse(method_exists($worker, 'getArg'));
        self::assertSame(['workerIndex' => 1, 'config' => $config], $worker->getConfig()->getArg());
        self::assertInstanceOf(Watchdog::class, $registry->getProcess('Demo.SyncInvoker.Watchdog'));
        self::assertSame([], $registry->getProcessInfoList());
        self::assertSame([], $invoker->workerInfo());
        self::assertInstanceOf(Client::class, $invoker->invoke());

        $bridge = (new ProcessConfig('bridge'))->setProcessName('Bridge')->setProcessGroup('Demo');
        $registry->addProcess(new class($bridge) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
            }
        });
        $server = $this->createMock(Server::class);
        $server->expects(self::exactly(4))->method('addProcess')->willReturn(0);
        $registry->attachToServer($server);
    }

    public function testCallOutsideCoroutineFailsEvenWhenNoWorkerIsAvailable(): void
    {
        $client = new Client(new WorkerRegistry(['offline.sock']), 0.01);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Swoole coroutine');
        $client->ping();
    }

    public function testSerialWorkerPathsAreStableAcrossRegistries(): void
    {
        $config = new Config(['serverName' => 'ServerA1', 'workerNum' => 2, 'tempDir' => '/tmp']);
        [$first, $second] = WorkerRegistry::fromConfig($config)->slots();
        $worker = new Worker($config, 0, $first);

        self::assertFalse($worker->getConfig()->isAsyncCallback());
        self::assertSame('/tmp/SyncInvoker.ServerA1.0.sock', $worker->getConfig()->getSocketFile());
        self::assertSame('/tmp/SyncInvoker.ServerA1.1.sock', $second->socketPath);
        self::assertFalse($first->isIdle());

        $config->setTempDir('/tmp/');
        $restarted = WorkerRegistry::fromConfig($config);
        self::assertSame($first->socketPath, $restarted->slot(0)->socketPath);
        self::assertSame($second->socketPath, $restarted->slot(1)->socketPath);
    }

    public function testLongSocketPathsAreRejectedBeforeFork(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WorkerRegistry::fromConfig(new Config(['serverName' => str_repeat('a', 120)]));
    }

    public function testBindFailureIsReportedBeforeFork(): void
    {
        $config = new Config(['tempDir' => '/tmp/si-missing-' . bin2hex(random_bytes(5))]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not listen');
        WorkerRegistry::fromConfig($config);
    }

    public function testServerNameRejectsNonAlphanumericValues(): void
    {
        $config = new Config();
        foreach (['', 'server-name', 'server_name', 'server/name', "name\n", '名字'] as $name) {
            try {
                $config->setServerName($name);
                self::fail('Expected an invalid serverName to be rejected');
            } catch (\InvalidArgumentException) {
                self::assertSame('EasySwoole', $config->getServerName());
            }
        }
    }

    public function testServerNameIsValidatedWhenConfigIsLoadedFromArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(['serverName' => '../server']);
    }

    public function testMaxExecuteNumDefaultsToUnlimitedAndCanBeConfigured(): void
    {
        $config = new Config();
        self::assertSame(0, $config->getMaxExecuteNum());
        $config->setMaxExecuteNum(100);
        self::assertSame(100, $config->getMaxExecuteNum());
        self::assertSame(2, (new Config(['maxExecuteNum' => 2]))->getMaxExecuteNum());

        $this->expectException(\InvalidArgumentException::class);
        $config->restore(['maxExecuteNum' => -1]);
    }

    public function testArrayConfigValidatesWorkerStartCallbackBeforeRegistration(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('setOnWorkerStart');
        new Config(['onWorkerStart' => 'invalidStartCallback']);
    }

    public function testRestoreUsesSettersAndAllowsClearingWorkerStartCallback(): void
    {
        $callback = static function (Worker $worker): void {};
        $config = new Config(['onWorkerStart' => $callback]);
        self::assertSame($callback, $config->getOnWorkerStart());
        try {
            $config->restore(['onWorkerStart' => 123]);
            self::fail('Expected an invalid callback to be rejected');
        } catch (\TypeError $error) {
            self::assertSame($callback, $config->getOnWorkerStart());
        }
        self::assertSame($config, $config->restore(['onWorkerStart' => null]));
        self::assertNull($config->getOnWorkerStart());
    }

    public function testWorkerCountMustBePositive(): void
    {
        $config = new Config(['workerNum' => 1]);
        self::assertSame(1, $config->getWorkerNum());
        try {
            $config->setWorkerNum(0);
            self::fail('A pool needs at least one worker');
        } catch (\InvalidArgumentException) {
            self::assertSame(1, $config->getWorkerNum());
        }

        $this->expectException(\InvalidArgumentException::class);
        new Config(['workerNum' => -1]);
    }

    public function testCallerCanRegisterMoreThan256Workers(): void
    {
        $config = new Config(['workerNum' => 257, 'driver' => new class extends AbstractDriver {}]);
        $registry = new ProcessRegistry(1024);
        (new SyncInvoker($config))->attachRegistry($registry);
        self::assertCount(258, $registry->getProcessList());
        self::assertInstanceOf(Worker::class, $registry->getProcess('EasySwoole.SyncInvoker.Worker.256'));
        self::assertInstanceOf(Watchdog::class, $registry->getProcess('EasySwoole.SyncInvoker.Watchdog'));
    }

    public function testWatchdogIntervalIsInMillisecondsAndMustBePositive(): void
    {
        $config = new Config();
        self::assertSame(50, $config->getWatchdogInterval());
        $config->setWatchdogInterval(20);
        self::assertSame(20, $config->getWatchdogInterval());
        self::assertSame(100, (new Config(['watchdogInterval' => 100]))->getWatchdogInterval());

        try {
            $config->setWatchdogInterval(0);
            self::fail('Expected a positive watchdog interval');
        } catch (\InvalidArgumentException) {
            self::assertSame(20, $config->getWatchdogInterval());
        }
        $this->expectException(\InvalidArgumentException::class);
        new Config(['watchdogInterval' => -1]);
    }
}
