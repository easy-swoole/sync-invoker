<?php

namespace EasySwoole\SyncInvoker\Protocol;

class Command
{
    private int $reservationId = 0;

    public function __construct(
        protected ?string $action = null,
        protected array $arg = [],
        protected ?float $expireTime = null,
        private bool $limitWorkerLife = false,
    ) {
    }

    // Driver hooks can inspect the reservation, but only the request header carries it.
    public function __sleep(): array
    {
        return ['action', 'arg', 'expireTime', 'limitWorkerLife'];
    }

    public function getReservationId(): int
    {
        return $this->reservationId;
    }

    public function setReservationId(int $reservationId): void
    {
        $this->reservationId = $reservationId;
    }

    public function shouldLimitWorkerLife(): bool
    {
        return $this->limitWorkerLife;
    }

    public function setLimitWorkerLife(bool $limitWorkerLife): void
    {
        $this->limitWorkerLife = $limitWorkerLife;
    }

    public function getAction(): ?string
    {
        return $this->action;
    }

    public function setAction(string $action): void
    {
        $this->action = $action;
    }

    public function getArg(): array
    {
        return $this->arg;
    }

    public function setArg(array $arg): void
    {
        $this->arg = $arg;
    }

    public function getExpireTime(): ?float
    {
        return $this->expireTime;
    }

    public function setExpireTime(float $expireTime): void
    {
        $this->expireTime = $expireTime;
    }
}
