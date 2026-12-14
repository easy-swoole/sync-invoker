<?php


namespace EasySwoole\SyncInvoker\Driver;

use EasySwoole\SyncInvoker\Exception\Exception;
use EasySwoole\SyncInvoker\Protocol\Command;

abstract class AbstractDriver
{
    /** @var array<string, true> */
    private array $allowMethods = [];
    private ?Command $request = null;
    private mixed $response = null;

    public function __construct()
    {
        $class = new \ReflectionClass(static::class);
        $internal = new \ReflectionClass(self::class);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if (!str_starts_with($name, '__') && !$internal->hasMethod($name)) {
                $this->allowMethods[$name] = true;
            }
        }
    }

    public function __hook(Command $command): mixed
    {
        $this->request = $command;
        $this->response = null;
        try {
            if (!$this->onRequest($command)) {
                return $this->response;
            }
            $action = $command->getAction();
            if (isset($this->allowMethods[$action])) {
                $this->{$action}(...$command->getArg());
            } else {
                $this->actionNotFound();
            }
            $this->afterRequest();
            return $this->response;
        } catch (\Throwable $throwable) {
            $this->onException($throwable);
            return $this->response;
        } finally {
            $this->request = null;
            $this->response = null;
        }
    }

    protected function onRequest(Command $command): bool
    {
        return true;
    }

    protected function afterRequest(): void
    {

    }

    protected function getRequest(): Command
    {
        return $this->request;
    }

    public function response(mixed $response): void
    {
        $this->response = $response;
    }

    protected function actionNotFound(): void
    {
        throw new Exception("action {$this->getRequest()->getAction()} not found");
    }

    protected function onException(\Throwable $throwable): void
    {
        throw $throwable;
    }
}
