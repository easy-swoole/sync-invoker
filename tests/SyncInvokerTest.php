<?php

namespace EasySwoole\SyncInvoker\Tests;

use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\SyncInvoker;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Swoole\Table;

final class SyncInvokerTest extends TestCase
{
    public function testInvokeHasFifteenSecondNonNullableDefault(): void
    {
        $parameter = (new ReflectionMethod(SyncInvoker::class, 'invoke'))->getParameters()[0];

        self::assertFalse($parameter->allowsNull());
        self::assertSame(15.0, $parameter->getDefaultValue());
    }

    public function testWorkerTableIsCreatedDuringConstruction(): void
    {
        $config = new Config();
        $config->setWorkerNum(2);
        $invoker = new SyncInvoker($config);

        $property = new ReflectionProperty(SyncInvoker::class, 'workerTable');
        $table = $property->getValue($invoker);

        self::assertInstanceOf(Table::class, $table);
        self::assertSame(0, $table->count());
    }

    public function testWorkerInfoReturnsProcessTableRows(): void
    {
        $invoker = new SyncInvoker();
        $property = new ReflectionProperty(SyncInvoker::class, 'workerTable');
        /** @var Table $table */
        $table = $property->getValue($invoker);
        $table->set('5', ['isAvailable' => 1, 'pId' => 12345]);
        $table->set('9', ['isAvailable' => 0, 'pId' => 12346]);

        self::assertSame([
            0 => ['isAvailable' => 1, 'pId' => 12345],
            1 => ['isAvailable' => 0, 'pId' => 12346],
        ], $invoker->workerInfo());
    }

    public function testEveryWorkerGetsItsOwnSerialListenerEvenWithTheSameName(): void
    {
        $config = new Config(['serverName' => 'ServerA1', 'workerNum' => 2, 'tempDir' => '/tmp']);
        [$first, $second] = (new SyncInvoker($config))->__generateWorkerProcess();
        [$other] = (new SyncInvoker($config))->__generateWorkerProcess();
        $path = $first->getConfig()->getSocketFile();
        self::assertFalse($first->getConfig()->isAsyncCallback());
        self::assertStringStartsWith('/tmp/SyncInvoker.ServerA1.', $path);
        self::assertNotSame($path, $second->getConfig()->getSocketFile());
        self::assertNotSame($path, $other->getConfig()->getSocketFile());
        self::assertFileDoesNotExist($path);
        self::assertFalse($first->getArg()['registry']->slot(0)->isIdle());
    }

    public function testLongSocketPathsAreRejectedBeforeFork(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SyncInvoker(new Config(['serverName' => str_repeat('a', 120)])))->__generateWorkerProcess();
    }

    public function testBindFailureIsReportedBeforeFork(): void
    {
        $config = new Config(['tempDir' => '/tmp/si-missing-' . bin2hex(random_bytes(5))]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not listen');
        (new SyncInvoker($config))->__generateWorkerProcess();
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

    public function testWorkerCountMustFitTheSharedTable(): void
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
