<?php

namespace EasySwoole\SyncInvoker;

use EasySwoole\Spl\SplBean;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;

class Config extends SplBean
{
    protected string $serverName = 'EasySwoole';
    protected int $workerNum = 3;
    protected int $maxExecuteNum = 0;
    protected int $watchdogInterval = 50;
    protected string $tempDir;
    protected AbstractDriver $driver;
    /** @var callable|null */
    protected mixed $onWorkerStart = null;

    public function getWorkerNum(): int
    {
        return $this->workerNum;
    }

    public function setWorkerNum(int $workerNum): void
    {
        if ($workerNum < 1 || $workerNum > WorkerRegistry::CAPACITY) {
            throw new \InvalidArgumentException('workerNum must be between 1 and ' . WorkerRegistry::CAPACITY);
        }
        $this->workerNum = $workerNum;
    }

    public function getWatchdogInterval(): int
    {
        return $this->watchdogInterval;
    }

    public function setWatchdogInterval(int $watchdogInterval): void
    {
        if ($watchdogInterval < 1 || $watchdogInterval > 0x7fffffff) {
            throw new \InvalidArgumentException('watchdogInterval must be between 1 and 2147483647 milliseconds');
        }
        $this->watchdogInterval = $watchdogInterval;
    }

    public function getMaxExecuteNum(): int
    {
        return $this->maxExecuteNum;
    }

    public function setMaxExecuteNum(int $maxExecuteNum): void
    {
        if ($maxExecuteNum < 0) {
            throw new \InvalidArgumentException('maxExecuteNum must be greater than or equal to 0');
        }
        $this->maxExecuteNum = $maxExecuteNum;
    }

    public function getTempDir(): string
    {
        return $this->tempDir;
    }

    public function setTempDir(string $tempDir): void
    {
        $this->tempDir = $tempDir;
    }

    public function getDriver(): AbstractDriver
    {
        return $this->driver;
    }

    public function setDriver(AbstractDriver $driver): void
    {
        $this->driver = $driver;
    }

    public function getServerName(): string
    {
        return $this->serverName;
    }

    public function setServerName(string $serverName): void
    {
        if (!preg_match('/\A[A-Za-z0-9]+\z/', $serverName)) {
            throw new \InvalidArgumentException('serverName must contain only ASCII letters and digits');
        }
        $this->serverName = $serverName;
    }

    public function restore(array $data = []): static
    {
        foreach (['serverName', 'workerNum', 'maxExecuteNum', 'watchdogInterval'] as $key) {
            if (array_key_exists($key, $data)) {
                $setter = 'set' . ucfirst($key);
                $this->{$setter}($data[$key]);
                unset($data[$key]);
            }
        }
        return parent::restore($data);
    }

    public function validate(): void
    {
        if (!isset($this->driver)) {
            throw new \LogicException('Configure a Driver with setDriver() before attachServer()');
        }
    }

    public function getOnWorkerStart(): ?callable
    {
        return $this->onWorkerStart;
    }

    public function setOnWorkerStart(?callable $onWorkerStart): void
    {
        $this->onWorkerStart = $onWorkerStart;
    }

    protected function initialize(): void
    {
        if (empty($this->tempDir)) {
            $this->tempDir = sys_get_temp_dir();
        }
    }
}
