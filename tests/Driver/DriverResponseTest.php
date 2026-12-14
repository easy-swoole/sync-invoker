<?php

namespace EasySwoole\SyncInvoker\Tests\Driver;

use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\Protocol\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DriverResponseTest extends TestCase
{
    #[DataProvider('nextRequests')]
    public function testResponseBelongsToCurrentRequest(string $action, ?string $expected): void
    {
        $driver = new ResponseDriver();
        self::assertSame('first', $driver->__hook($this->command('respond')));
        self::assertSame($expected, $driver->__hook($this->command($action)));
    }

    public function testDriverReleasesRequestAndResponseWhenCallEnds(): void
    {
        $driver = new ResponseDriver();
        $request = $this->command('makeResult');
        $inputRef = \WeakReference::create($request);
        $result = $driver->__hook($request);
        $outputRef = \WeakReference::create($result);
        unset($request, $result);

        self::assertNull($inputRef->get());
        self::assertNull($outputRef->get());
    }

    public function testMissingActionAndMagicMethodsUseFallbackWithoutForwardingArguments(): void
    {
        $driver = new ResponseDriver();
        foreach (['missing', '__serialize', '__unserialize'] as $name) {
            $request = $this->command($name);
            $request->setArg(['unknownNamedArg' => 'value']);
            self::assertSame('missing: ' . $name, $driver->__hook($request));
        }
    }

    public static function nextRequests(): array
    {
        return [
            'action sets no response' => ['noResponse', null],
            'onRequest short-circuits without a response' => ['blocked', null],
            'onRequest short-circuits with its own response' => ['blockedWithResponse', 'blocked'],
        ];
    }

    private function command(string $action): Command
    {
        $command = new Command();
        $command->setAction($action);
        return $command;
    }
}

final class ResponseDriver extends AbstractDriver
{
    public function respond(): void
    {
        $this->response('first');
    }

    public function makeResult(): void
    {
        $this->response(new \stdClass());
    }

    public function __serialize(): array
    {
        return [];
    }

    public function __unserialize(array $data): void
    {
    }

    protected function actionNotFound(): void
    {
        $this->response('missing: ' . $this->getRequest()->getAction());
    }

    public function noResponse(): void
    {
    }

    protected function onRequest(Command $command): bool
    {
        if ($command->getAction() === 'blockedWithResponse') {
            $this->response('blocked');
            return false;
        }
        return $command->getAction() !== 'blocked';
    }
}
