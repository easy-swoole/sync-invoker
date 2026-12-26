<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\SyncInvoker\Config;
use Swoole\Process;
use Swoole\Timer;

final class Watchdog extends AbstractProcess
{
    private int $interval;
    private ?int $timerId = null;

    public function __construct(Config $config, private WorkerRegistry $registry)
    {
        $this->interval = $config->getWatchdogInterval();
        $group = $config->getServerName() . '.SyncInvoker';
        $process = new ProcessConfig('watchdog');
        $process->setProcessGroup($group);
        $process->setProcessName($group . '.Watchdog');
        parent::__construct($process);
    }

    protected function run(mixed $arg): void
    {
        foreach ($this->registry->slots() as $slot) {
            $slot->retryInterruptedClaim();
        }
        $timerId = Timer::tick($this->interval, $this->scan(...));
        if ($timerId === false) {
            throw new \RuntimeException('Could not start the worker watchdog');
        }
        $this->timerId = $timerId;
    }

    protected function onShutDown(): void
    {
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
            $this->timerId = null;
        }
    }

    private function scan(): void
    {
        $now = hrtime(true);
        foreach ($this->registry->slots() as $slot) {
            $slot->reclaim($now);
            $claim = $slot->claimExpiredTask($now);
            if ($claim === null) {
                continue;
            }

            $sent = false;
            try {
                $sent = Process::kill($claim['pid'], SIGKILL);
            } finally {
                if (!$sent) {
                    $slot->cancelTermination($claim['taskId']);
                }
            }
        }
    }
}
