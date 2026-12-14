<?php

namespace EasySwoole\SyncInvoker\Transport;

use Swoole\Coroutine\Socket;
use Swoole\Coroutine\System;

/** Bound once before fork. All workers inherit the same kernel accept queue. */
final class UnixListener
{
    /** @var resource */
    private $stream;
    private int $ownerPid;
    private int $inode;
    private ?Socket $socket = null;

    public function __construct(public readonly string $path)
    {
        // PHP streams may silently truncate a long Unix socket path.
        if (strlen($path) > (PHP_OS_FAMILY === 'Linux' ? 107 : 103)) {
            throw new \InvalidArgumentException("Unix socket path is too long: {$path}");
        }
        $context = stream_context_create(['socket' => ['backlog' => 2048]]);
        $this->stream = @stream_socket_server(
            'unix://' . $path,
            $errno,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );
        if ($this->stream === false) {
            throw new \RuntimeException("Could not listen on {$path}: {$error}", $errno);
        }
        $this->ownerPid = getmypid();
        $this->inode = fileinode($path);
        if (!chmod($path, 0600) || !stream_set_blocking($this->stream, false)) {
            fclose($this->stream);
            $this->unlinkOwnedSocket();
            throw new \RuntimeException("Could not configure Unix socket {$path}");
        }
    }

    public function accept(): Socket|false
    {
        // Import only after fork, into this worker's coroutine reactor.
        if ($this->socket === null) {
            $socket = Socket::import($this->stream);
            if ($socket === false) {
                throw new \RuntimeException("Could not import Unix socket {$this->path}");
            }
            $this->socket = $socket;
        }

        // Another worker can win accept() after several workers wake up.
        if (!System::waitEvent($this->stream, SWOOLE_EVENT_READ, 0.1)) {
            return false;
        }
        return $this->socket->accept(0.1);
    }

    public function __destruct()
    {
        // Never shutdown() a shared listener or unlink it from a child process.
        $this->unlinkOwnedSocket();
    }

    private function unlinkOwnedSocket(): void
    {
        if (getmypid() === $this->ownerPid) {
            clearstatcache(true, $this->path);
            if (@fileinode($this->path) === $this->inode) {
                unlink($this->path);
            }
        }
    }
}
