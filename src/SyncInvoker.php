<?php

namespace EasySwoole\SyncInvoker;

use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;
use Swoole\Server;

class SyncInvoker
{
    protected Config $config;
    private ?WorkerRegistry $registry = null;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function workerInfo(): array
    {
        return $this->registry?->workerInfo() ?? [];
    }

    public function invoke(float $timeout = 15.0): Client
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be finite and greater than 0');
        }
        if ($this->registry === null) {
            throw new Exception('SyncInvoker must be attached to server before invoke');
        }
        return new Client($this->registry, $timeout);
    }

    public function attachServer(Server $server): void
    {
        if ($this->registry !== null) {
            throw new Exception('can not attach server twice');
        }
        $this->config->validate();
        $registry = WorkerRegistry::fromConfig($this->config);
        foreach ($registry->slots() as $index => $slot) {
            $worker = new Worker($this->config, $index, $slot);
            $server->addProcess($worker->getProcess());
        }
        $watchdog = new Watchdog($this->config, $registry);
        $server->addProcess($watchdog->getProcess());
        $this->registry = $registry;
    }
}
