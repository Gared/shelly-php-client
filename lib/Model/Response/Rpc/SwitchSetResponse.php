<?php
declare(strict_types=1);

namespace ShellyClient\Model\Response\Rpc;

class SwitchSetResponse
{
    public function __construct(private bool $wasOn)
    {
    }

    public function wasOn(): bool
    {
        return $this->wasOn;
    }
}
