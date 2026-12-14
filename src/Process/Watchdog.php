<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\Component\Process\Config as ProcessConfig;
use EasySwoole\SyncInvoker\Config;
use Swoole\Process;

final class Watchdog extends AbstractProcess
{
    private int $interval;

    public function __construct(Config $config, private WorkerRegistry $registry)
    {
        $this->interval = $config->getWatchdogInterval();
        $group = $config->getServerName() . '.SyncInvoker';
        $process = new ProcessConfig();
        $process->setProcessGroup($group);
        $process->setProcessName($group . '.Watchdog');
        $process->setPipeType(ProcessConfig::PIPE_TYPE_NONE);
        parent::__construct($process);
    }

    protected function run(mixed $arg): void
    {
        foreach ($this->registry->slots() as $slot) {
            $slot->retryInterruptedClaim();
        }
        if (!$this->addTick($this->interval, $this->scan(...))) {
            throw new \RuntimeException('Could not start the worker watchdog');
        }
    }

    private function scan(): void
    {
        $now = hrtime(true);
        foreach ($this->registry->slots() as $slot) {
            $slot->reclaim($now);
            $taskId = $slot->expiredTask($now);
            if ($taskId === null) {
                continue;
            }
            $pid = $slot->claimTimeout($taskId);
            if ($pid === null) {
                continue;
            }

            $sent = false;
            try {
                $sent = Process::kill($pid, SIGKILL);
            } finally {
                if (!$sent) {
                    $slot->cancelTermination($taskId);
                }
            }
        }
    }
}
