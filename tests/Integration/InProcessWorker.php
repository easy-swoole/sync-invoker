<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Process\Worker;

/** Run the same listener lifecycle as a child process in the test coroutine. */
final class InProcessWorker extends Worker
{
    public function serve(): void
    {
        $this->invokeRun();
    }

    public function stop(): void
    {
        $this->onShutDown();
    }
}
