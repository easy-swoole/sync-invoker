<?php

namespace EasySwoole\SyncInvoker;

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\SyncInvoker\Client\Client;
use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Process\Watchdog;
use EasySwoole\SyncInvoker\Process\Worker;
use EasySwoole\SyncInvoker\Process\WorkerRegistry;

class SyncInvoker
{
    protected Config $config;
    private ?WorkerRegistry $workers = null;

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
        return $this->workers?->workerInfo() ?? [];
    }

    public function invoke(float $timeout = 15.0): Client
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be finite and greater than 0');
        }
        if ($this->workers === null) {
            throw new Exception('Call attachRegistry() before invoke()');
        }
        return new Client($this->workers, $timeout);
    }

    public function attachRegistry(ProcessRegistry $registry): void
    {
        if ($this->workers !== null) {
            throw new Exception('SyncInvoker is already attached to a process registry');
        }
        $this->config->validate();
        $workers = WorkerRegistry::fromConfig($this->config);

        // Finish constructing all definitions before changing the caller's registry.
        $processes = [];
        foreach ($workers->slots() as $index => $slot) {
            $processes[] = new Worker($this->config, $index, $slot);
        }
        $processes[] = new Watchdog($this->config, $workers);

        foreach ($processes as $process) {
            $registry->addProcess($process);
        }
        $this->workers = $workers;
    }
}
