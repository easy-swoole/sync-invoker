<?php

namespace EasySwoole\SyncInvoker\Tests\Transport;

use EasySwoole\SyncInvoker\Transport\UnixListener;
use PHPUnit\Framework\TestCase;

final class UnixListenerTest extends TestCase
{
    public function testFailedSecondBindDoesNotStealPathAndOwnerCleansUp(): void
    {
        $path = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(6)) . '.sock';
        $listener = new UnixListener($path);
        $inode = fileinode($path);
        try {
            new UnixListener($path);
            self::fail('A second listener should not replace an existing socket');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Could not listen', $error->getMessage());
            clearstatcache(true, $path);
            self::assertSame($inode, fileinode($path));
        }
        unset($listener);
        self::assertFileDoesNotExist($path);
    }

    public function testOwnerDoesNotRemoveReplacementFile(): void
    {
        $path = sys_get_temp_dir() . '/si-' . bin2hex(random_bytes(6)) . '.sock';
        $listener = new UnixListener($path);
        rename($path, $path . '.old');
        try {
            file_put_contents($path, 'replacement');
            unset($listener);
            self::assertSame('replacement', file_get_contents($path));
        } finally {
            unlink($path . '.old');
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    public function testLongPathsAreRejectedRatherThanTruncated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new UnixListener(sys_get_temp_dir() . '/' . str_repeat('x', 120));
    }
}
