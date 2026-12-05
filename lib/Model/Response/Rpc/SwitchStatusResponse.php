<?php
declare(strict_types=1);

namespace ShellyClient\Model\Response\Rpc;

class SwitchStatusResponse
{
    public function __construct(
        private int $id,
        private string $source,
        private bool $output,
        private ?float $power,
        private ?float $voltage,
        private ?float $current,
        private ?float $totalEnergy
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function isOn(): bool
    {
        return $this->output;
    }

    public function getPower(): ?float
    {
        return $this->power;
    }

    public function getVoltage(): ?float
    {
        return $this->voltage;
    }

    public function getCurrent(): ?float
    {
        return $this->current;
    }

    public function getTotalEnergy(): ?float
    {
        return $this->totalEnergy;
    }
}
