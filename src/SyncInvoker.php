<?php


namespace EasySwoole\SyncInvoker;


use EasySwoole\Component\Process\Config as ProcessConfig;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use EasySwoole\SyncInvoker\Transport\UnixListener;
use Swoole\Server;
use Swoole\Table;

class SyncInvoker
{
    protected Config $config;

    protected bool $hasAttach = false;

    protected Table $workerTable;
    private WorkerRegistry $registry;
    private UnixListener $listener;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
        $this->workerTable = WorkerRegistry::createTable();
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
        $this->listener ??= new UnixListener($this->getSocket());
        $this->registry ??= new WorkerRegistry($this->workerTable, $workerNum);
        $workers = [];
        for ($i = 0; $i < $workerNum; ++$i) {
            $config = new ProcessConfig();
            $config->setProcessGroup("{$this->config->getServerName()}.SyncInvoker");
            $config->setProcessName("{$this->config->getServerName()}.SyncInvoker.Worker.{$i}");
            $config->setArg([
                'workerIndex' => $i,
                'workerTable' => $this->workerTable,
                'listener' => $this->listener,
                'registry' => $this->registry,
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
        return new Client($this->listener->path, timeout: $timeout);
    }

    private function getSocket(): string
    {
        // Each launch owns its path, even if another server is still draining.
        $suffix = bin2hex(random_bytes(4));
        return "{$this->config->getTempDir()}/SyncInvoker.{$this->config->getServerName()}.{$suffix}.sock";
    }

    public function attachServer(Server $server): void
    {
        if ($this->hasAttach) {
            throw new Exception("can not attach server twice");
        }
        foreach ($this->__generateWorkerProcess() as $worker) {
            $server->addProcess($worker->getProcess());
        }
        $watchdog = new Watchdog($this->config, $this->registry);
        $server->addProcess($watchdog->getProcess());
        $this->hasAttach = true;
    }
}
