<?php

namespace EasySwoole\SyncInvoker;

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use Swoole\Server;

class SyncInvoker
{
    protected Config $config;
    private ?WorkerRegistry $workers = null;
    private ?ProcessRegistry $processRegistry = null;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function getProcessRegistry(): ?ProcessRegistry
    {
        return $this->processRegistry;
    }

    public function workerInfo(): array
    {
        return $this->workers?->workerInfo() ?? [];
    }

    public function invoke(float $timeout = 15.0): Client
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be finite and greater than 0');
        }
        if ($this->workers === null) {
            throw new Exception('SyncInvoker must be attached to server before invoke');
        }
        return new Client($this->workers, $timeout);
    }

    public function attachServer(Server $server): void
    {
        if ($this->processRegistry !== null) {
            throw new Exception('can not attach server twice');
        }
        $this->config->validate();
        $workers = WorkerRegistry::fromConfig($this->config);
        $processes = new ProcessRegistry();
        foreach ($workers->slots() as $index => $slot) {
            $processes->addProcess(new Worker($this->config, $index, $slot));
        }
        $processes->addProcess(new Watchdog($this->config, $workers));
        $processes->attachToServer($server);

        $this->processRegistry = $processes;
        $this->workers = $workers;
    }
}
