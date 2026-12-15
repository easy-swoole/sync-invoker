<?php

namespace EasySwoole\SyncInvoker\Tests;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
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
        $server = $this->createMock(Server::class);
        $server->expects(self::never())->method('addProcess');
        $invoker = new SyncInvoker();
        self::assertSame([], $invoker->workerInfo());
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('setDriver');
        $invoker->attachServer($server);
    }

    public function testAttachCreatesWorkersAndWatchdog(): void
    {
        $config = new Config(['workerNum' => 2]);
        $config->setDriver(new class extends AbstractDriver {});
        $invoker = new SyncInvoker($config);
        $server = $this->createMock(Server::class);
        $server->expects(self::exactly(3))->method('addProcess')->willReturn(0);
        $invoker->attachServer($server);
        self::assertSame([], $invoker->workerInfo());
        self::assertInstanceOf(Client::class, $invoker->invoke());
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

    public function testWorkerCountMustFitTheRegistryCapacity(): void
    {
        $config = new Config(['workerNum' => 1]);
        self::assertSame(1, $config->getWorkerNum());
        $config->setWorkerNum(256);
        self::assertSame(256, $config->getWorkerNum());
        try {
            $config->setWorkerNum(0);
            self::fail('A pool needs at least one worker');
        } catch (\InvalidArgumentException) {
            self::assertSame(256, $config->getWorkerNum());
        }

        $this->expectException(\InvalidArgumentException::class);
        new Config(['workerNum' => 257]);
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
