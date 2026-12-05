<?php
declare(strict_types=1);

namespace ShellyClient\HTTP;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use ShellyClient\Model\Request\SettingsActionsRequest;
use ShellyClient\Model\Request\SettingsLightRequest;
use ShellyClient\Model\Request\SettingsRequest;
use ShellyClient\Model\Request\MeterRequest;
use ShellyClient\Model\Request\RelayRequest;
use ShellyClient\Model\Request\StatusRequest;
use ShellyClient\Model\Request\LightRequest;
use ShellyClient\Model\Response\SettingsActionsResponse;
use ShellyClient\Model\Response\SettingsLightResponse;
use ShellyClient\Model\Response\SettingsResponse;
use ShellyClient\Model\Response\MeterResponse;
use ShellyClient\Model\Response\RelayResponse;
use ShellyClient\Model\Response\StatusResponse;
use ShellyClient\Model\Response\LightResponse;

interface ClientInterface
{
    public function getHttpClient(): GuzzleClientInterface;

    public function getSettings(SettingsRequest $request): SettingsResponse;

    public function getMeter(MeterRequest $request): MeterResponse;

    public function getRelay(RelayRequest $request): RelayResponse;

    public function getStatus(StatusRequest $request): StatusResponse;

    public function getActions(SettingsActionsRequest $request): SettingsActionsResponse;

    public function getSettingsLight(SettingsLightRequest $request): SettingsLightResponse;

    public function getLight(LightRequest $request): LightResponse;

    public function getDeviceName(): ?string;

    public function getBaseUrl(): string;
}
