<?php


namespace EasySwoole\SyncInvoker;


use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\TaskRegistry;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerPool;
use Swoole\Server;
use Swoole\Table;

class SyncInvoker
{
    protected Config $config;

    protected bool $hasAttach = false;

    protected Table $workerTable;
    private TaskRegistry $tasks;
    /** @var array<int, string> */
    private array $sockets = [];

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
        $this->workerTable = WorkerPool::createTable();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function workerInfo(): array
    {
        return iterator_to_array($this->workerTable, false);
    }

    /** @internal Generate all worker processes before the server forks. */
    public function __generateWorkerProcess(): array
    {
        $workerNum = $this->config->getWorkerNum();
        $this->tasks ??= new TaskRegistry($workerNum);
        $workers = [];
        for ($i = 0; $i < $workerNum; ++$i) {
            $config = new UnixProcessConfig();
            $config->setProcessGroup("{$this->config->getServerName()}.SyncInvoker");
            $config->setProcessName("{$this->config->getServerName()}.SyncInvoker.Worker.{$i}");
            $this->sockets[$i] = $this->getSocket($i);
            $config->setSocketFile($this->sockets[$i]);
            $config->setAsyncCallback(false);
            $config->setArg([
                'workerIndex' => $i,
                'workerTable' => $this->workerTable,
                'tasks' => $this->tasks,
                'config' => $this->config
            ]);
            $workers[] = new Worker($config);
        }
        return $workers;
    }

    public function invoke(float $timeout = 15.0): Client
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be finite and greater than 0');
        }
        if (!$this->hasAttach) {
            throw new Exception('SyncInvoker must be attached to server before invoke');
        }
        return new Client($this->sockets, $this->workerTable, $timeout, $this->tasks);
    }

    private function getSocket(int $index): string
    {
        return "{$this->config->getTempDir()}/SyncInvoker.{$this->config->getServerName()}.{$index}.sock";
    }

    public function attachServer(Server $server): void
    {
        if ($this->hasAttach) {
            throw new Exception("can not attach server twice");
        }
        foreach ($this->__generateWorkerProcess() as $worker) {
            $server->addProcess($worker->getProcess());
        }
        $watchdog = new Watchdog($this->config, $this->workerTable, $this->tasks);
        $server->addProcess($watchdog->getProcess());
        $this->hasAttach = true;
    }
}
