<?php

namespace EasySwoole\SyncInvoker\Tests\Integration;

use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Support\Deadline;
use EasySwoole\SyncInvoker\Transport\UnixClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UnixClientTest extends TestCase
{
    public static function brokenResponses(): array
    {
        $closed = 'Worker closed connection before completing response';
        return [
            'no response' => ['', $closed],
            'partial header' => ["\x00\x00", $closed],
            'partial body' => [pack('N', 4) . 'i:1', $closed],
            'zero length' => [pack('N', 0), 'Invalid worker response length'],
        ];
    }

    #[DataProvider('brokenResponses')]
    public function testBrokenResponseReportsTheReadFailure(string $bytes, string $message): void
    {
        $path = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(5)) . '.sock';
        $reply = null;
        try {
            Coroutine\run(static function () use ($path, $bytes, &$reply): void {
                $server = new Socket(AF_UNIX, SOCK_STREAM, 0);
                $server->bind($path);
                $server->listen();
                Coroutine::create(static function () use ($server, $bytes): void {
                    $peer = $server->accept(1.0);
                    $peer->recv(1, 1.0);
                    if ($bytes !== '') {
                        $peer->sendAll($bytes, 1.0);
                    }
                    $peer->close();
                });
                $reply = UnixClient::exchange($path, 'x', Deadline::after(1.0), Deadline::after(2.0));
                $server->close();
            });
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
        self::assertSame(ResponseStatus::TransportError, $reply->status);
        self::assertSame($message, $reply->msg);
    }
}
