<?php

namespace EasySwoole\SyncInvoker\Tests\Protocol;

use EasySwoole\SyncInvoker\Protocol\Command;
use EasySwoole\SyncInvoker\Protocol\Protocol;
use PHPUnit\Framework\TestCase;

final class CommandTest extends TestCase
{
    public function testCommandSurvivesUnixProtocolSerialization(): void
    {
        $command = new Command();
        self::assertFalse($command->shouldLimitWorkerLife());
        $command->setLimitWorkerLife(true);
        $token = 123456789123456;
        $command->setAction('blockingTask');
        $command->setArg(['value']);
        $command->setExpireTime(123.5);

        $packet = Protocol::encodeRequest($command, $token);
        $header = Protocol::requestHeader(substr($packet, 0, Protocol::REQUEST_HEADER_SIZE));
        $body = substr($packet, Protocol::REQUEST_HEADER_SIZE);
        self::assertSame(['length' => strlen($body), 'token' => $token], $header);
        self::assertStringNotContainsString('reservationId', $body);
        $copy = Protocol::decodeCommand($body, $header['token']);

        self::assertInstanceOf(Command::class, $copy);
        self::assertSame('blockingTask', $copy->getAction());
        self::assertSame(['value'], $copy->getArg());
        self::assertTrue($copy->shouldLimitWorkerLife());
        self::assertSame(123456789123456, $copy->getReservationId());
        self::assertSame(123.5, $copy->getExpireTime());
    }
}
