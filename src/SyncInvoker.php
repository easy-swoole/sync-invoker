<?php


namespace EasySwoole\SyncInvoker;


use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use Swoole\Server;
use Swoole\Table;

class SyncInvoker
{
    protected Config $config;

    protected bool $hasAttach = false;

    protected Table $workerTable;
    private WorkerRegistry $registry;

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
        $rows = [];
        foreach ($this->workerTable as $id => $row) {
            if (isset($this->registry)) {
                $row['isAvailable'] = (int) $this->registry->slot((int) $id)->isIdle();
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @internal Generate all worker processes before the server forks. */
    public function __generateWorkerProcess(): array
    {
        $this->registry ??= new WorkerRegistry($this->workerTable, $this->socketPaths($this->config->getWorkerNum()));
        $workers = [];
        foreach ($this->registry->slots() as $i => $slot) {
            $config = new UnixProcessConfig();
            $config->setSocketFile($slot->socketPath);
            $config->setAsyncCallback(false);
            $config->setProcessGroup("{$this->config->getServerName()}.SyncInvoker");
            $config->setProcessName("{$this->config->getServerName()}.SyncInvoker.Worker.{$i}");
            $config->setArg([
                'workerIndex' => $i,
                'workerTable' => $this->workerTable,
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
        return new Client($this->registry, $timeout);
    }

    /** @return list<string> */
    private function socketPaths(int $count): array
    {
        $dir = $this->config->getTempDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException("Could not listen in Unix socket directory {$dir}");
        }
        $suffix = bin2hex(random_bytes(4));
        $paths = [];
        for ($i = 0; $i < $count; ++$i) {
            $path = "{$dir}/SyncInvoker.{$this->config->getServerName()}.{$suffix}.{$i}.sock";
            if (strlen($path) > (PHP_OS_FAMILY === 'Linux' ? 107 : 103)) {
                throw new \InvalidArgumentException("Unix socket path is too long: {$path}");
            }
            $paths[] = $path;
        }
        return $paths;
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
