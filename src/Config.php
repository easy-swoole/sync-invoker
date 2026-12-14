<?php


namespace EasySwoole\SyncInvoker;


use EasySwoole\Spl\SplBean;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Process\WorkerPool;

class Config extends SplBean
{
    protected string $serverName = 'EasySwoole';
    protected int $workerNum = 3;
    protected int $maxExecuteNum = 0;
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
        if ($workerNum < 1 || $workerNum > WorkerPool::CAPACITY) {
            throw new \InvalidArgumentException('workerNum must be between 1 and ' . WorkerPool::CAPACITY);
        }
        $this->workerNum = $workerNum;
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

    /**
     * @return string
     */
    public function getServerName(): string
    {
        return $this->serverName;
    }

    /**
     * @param string $serverName
     */
    public function setServerName(string $serverName): void
    {
        if (!preg_match('/\A[A-Za-z0-9]+\z/', $serverName)) {
            throw new \InvalidArgumentException('serverName must contain only ASCII letters and digits');
        }
        $this->serverName = $serverName;
    }

    public function restore(array $data = []): static
    {
        if (array_key_exists('serverName', $data)) {
            $this->setServerName($data['serverName']);
            unset($data['serverName']);
        }
        if (array_key_exists('workerNum', $data)) {
            $this->setWorkerNum($data['workerNum']);
            unset($data['workerNum']);
        }
        if (array_key_exists('maxExecuteNum', $data)) {
            $this->setMaxExecuteNum($data['maxExecuteNum']);
            unset($data['maxExecuteNum']);
        }
        return parent::restore($data);
    }

    /**
     * @return callable|null
     */
    public function getOnWorkerStart(): ?callable
    {
        return $this->onWorkerStart;
    }

    /**
     * @param callable|null $onWorkerStart
     */
    public function setOnWorkerStart(?callable $onWorkerStart): void
    {
        $this->onWorkerStart = $onWorkerStart;
    }

    protected function initialize(): void
    {
        if(empty($this->tempDir)){
            $this->tempDir = sys_get_temp_dir();
        }
    }
}
