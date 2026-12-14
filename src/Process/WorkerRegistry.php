<?php

namespace EasySwoole\SyncInvoker\Process;

use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Support\Deadline;

final class WorkerRegistry
{
    public const CAPACITY = 256;

    /** @var list<WorkerSlot> */
    private array $slots = [];

    /** @param list<string> $socketPaths */
    public function __construct(array $socketPaths)
    {
        if (!$socketPaths || count($socketPaths) > self::CAPACITY) {
            throw new \InvalidArgumentException('Worker count must be between 1 and ' . self::CAPACITY);
        }
        foreach ($socketPaths as $path) {
            $this->slots[] = new WorkerSlot($path);
        }
    }

    public static function fromConfig(Config $config): self
    {
        $dir = $config->getTempDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException("Could not listen in Unix socket directory {$dir}");
        }
        $suffix = bin2hex(random_bytes(4));
        $paths = [];
        for ($i = 0; $i < $config->getWorkerNum(); ++$i) {
            $path = "{$dir}/SyncInvoker.{$config->getServerName()}.{$suffix}.{$i}.sock";
            if (strlen($path) > (PHP_OS_FAMILY === 'Linux' ? 107 : 103)) {
                throw new \InvalidArgumentException("Unix socket path is too long: {$path}");
            }
            $paths[] = $path;
        }
        return new self($paths);
    }

    /** @return list<WorkerSlot> */
    public function slots(): array
    {
        return $this->slots;
    }

    public function slot(int $workerId): WorkerSlot
    {
        return $this->slots[$workerId];
    }

    /** @return array{WorkerSlot, int}|null */
    public function tryAcquire(Deadline $deadline): ?array
    {
        $count = count($this->slots);
        $start = $count === 1 ? 0 : mt_rand(0, $count - 1);
        for ($i = 0; $i < $count; ++$i) {
            $slot = $this->slots[($start + $i) % $count];
            $token = $slot->reserve($deadline);
            if ($token !== null) {
                return [$slot, $token];
            }
        }
        return null;
    }

    /** @return list<array{isAvailable: int, pId: int}> */
    public function workerInfo(): array
    {
        $rows = [];
        foreach ($this->slots as $slot) {
            $pid = $slot->pid();
            if ($pid > 0) {
                $rows[] = ['isAvailable' => (int) $slot->isIdle(), 'pId' => $pid];
            }
        }
        return $rows;
    }
}
