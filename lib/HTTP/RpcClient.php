<?php
declare(strict_types=1);

namespace ShellyClient\HTTP;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\RequestOptions;
use ShellyClient\Exception\RpcException;
use ShellyClient\Model\Request\LightRequest;
use ShellyClient\Model\Request\MeterRequest;
use ShellyClient\Model\Request\RelayRequest;
use ShellyClient\Model\Request\SettingsActionsRequest;
use ShellyClient\Model\Request\SettingsLightRequest;
use ShellyClient\Model\Request\SettingsRequest;
use ShellyClient\Model\Request\StatusRequest;
use ShellyClient\Model\Response\LightResponse;
use ShellyClient\Model\Response\MeterResponse;
use ShellyClient\Model\Response\RelayResponse;
use ShellyClient\Model\Response\Rpc\RpcResponseMapper;
use ShellyClient\Model\Response\Rpc\SwitchSetResponse;
use ShellyClient\Model\Response\Rpc\SwitchStatusResponse;
use ShellyClient\Model\Response\SettingsActionsResponse;
use ShellyClient\Model\Response\SettingsLightResponse;
use ShellyClient\Model\Response\SettingsResponse;
use ShellyClient\Model\Response\StatusResponse;

readonly class RpcClient implements ClientInterface
{
    private GuzzleClientInterface $httpClient;
    private ?string $deviceName;

    public function __construct(
        private string $baseUrl,
        string|GuzzleClientInterface|null $deviceName = null,
        ?GuzzleClientInterface $client = null,
    ) {
        if ($deviceName instanceof GuzzleClientInterface) {
            $client ??= $deviceName;
            $this->deviceName = null;
        } else {
            $this->deviceName = $deviceName;
        }

        $this->httpClient = $client ?? new GuzzleClient([
            'base_uri' => $baseUrl,
            RequestOptions::TIMEOUT => 5,
            RequestOptions::CONNECT_TIMEOUT => 5,
        ]);
    }

    public function getHttpClient(): GuzzleClientInterface
    {
        return $this->httpClient;
    }

    public function setSwitch(int $id, bool $on, ?float $toggleAfter = null): SwitchSetResponse
    {
        $params = ['id' => $id, 'on' => $on];
        if ($toggleAfter !== null) {
            $params['toggle_after'] = $toggleAfter;
        }

        return $this->switchSetResponse($this->call('Switch.Set', $params));
    }

    public function toggleSwitch(int $id): SwitchSetResponse
    {
        return $this->switchSetResponse($this->call('Switch.Toggle', ['id' => $id]));
    }

    public function getSwitchStatus(int $id): SwitchStatusResponse
    {
        $result = $this->call('Switch.GetStatus', ['id' => $id]);
        if (!isset($result->id, $result->source, $result->output)
            || !is_int($result->id) || $result->id !== $id
            || !is_string($result->source) || !is_bool($result->output)) {
            throw new \UnexpectedValueException('Invalid Switch.GetStatus response');
        }

        $totalEnergy = null;
        if (property_exists($result, 'aenergy') && $result->aenergy !== null) {
            if (!$result->aenergy instanceof \stdClass || !isset($result->aenergy->total)) {
                throw new \UnexpectedValueException('Invalid Switch.GetStatus aenergy');
            }
            $totalEnergy = $this->optionalNumber($result->aenergy, 'total');
        }

        return new SwitchStatusResponse(
            $result->id,
            $result->source,
            $result->output,
            $this->optionalNumber($result, 'apower'),
            $this->optionalNumber($result, 'voltage'),
            $this->optionalNumber($result, 'current'),
            $totalEnergy
        );
    }

    private function switchSetResponse(\stdClass $result): SwitchSetResponse
    {
        if (!isset($result->was_on) || !is_bool($result->was_on)) {
            throw new \UnexpectedValueException('Invalid switch command response');
        }

        return new SwitchSetResponse($result->was_on);
    }

    private function optionalNumber(\stdClass $object, string $property): ?float
    {
        $value = $object->$property ?? null;
        if ($value !== null && !is_int($value) && !is_float($value)) {
            throw new \UnexpectedValueException('Invalid numeric field: ' . $property);
        }

        return $value === null ? null : (float) $value;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function call(string $method, array $params): \stdClass
    {
        $result = $this->callRpc($method, $params);
        if ($result === null) {
            throw new \UnexpectedValueException('Invalid RPC result for ' . $method);
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function callRpc(string $method, array $params): ?\stdClass
    {
        $response = $this->httpClient->request('POST', '/rpc', [
            RequestOptions::JSON => [
                'id' => 1,
                'src' => 'shelly-php-client',
                'method' => $method,
                'params' => (object) $params,
            ],
        ]);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new \RuntimeException('RPC HTTP request failed with status ' . $response->getStatusCode());
        }

        try {
            $frame = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Invalid JSON in RPC response', 0, $exception);
        }

        if (!$frame instanceof \stdClass || !isset($frame->id) || $frame->id !== 1
            || property_exists($frame, 'result') === property_exists($frame, 'error')) {
            throw new \UnexpectedValueException('Invalid RPC response frame');
        }
        if (property_exists($frame, 'error')) {
            if (!$frame->error instanceof \stdClass || !isset($frame->error->code, $frame->error->message)
                || !is_int($frame->error->code) || !is_string($frame->error->message)) {
                throw new \UnexpectedValueException('Invalid RPC error');
            }
            throw new RpcException($frame->error->message, $frame->error->code);
        }
        if ($frame->result !== null && !$frame->result instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid RPC result');
        }

        return $frame->result;
    }

    public function getSettings(SettingsRequest $request): SettingsResponse
    {
        $params = $request->getQueryParameters();
        unset($params['max_power']);
        $this->rejectUnsupported($params, 'settings');
        $power = $request->getMaxPower();
        if ($power !== null && $power < 0) {
            throw new \InvalidArgumentException('Maximum power must not be negative');
        }
        $config = $this->call('Shelly.GetConfig', []);
        if ($power !== null) {
            if (!isset($config->sys) || !$config->sys instanceof \stdClass) {
                throw new \UnexpectedValueException('Missing system configuration');
            }
            $switches = [];
            foreach (get_object_vars($config) as $key => $value) {
                if (preg_match('/^switch:(\d+)$/', $key, $matches) === 1) {
                    if (!$value instanceof \stdClass || !isset($value->id)
                        || !is_int($value->id) || $value->id !== (int) $matches[1]) {
                        throw new \UnexpectedValueException('Invalid switch configuration: ' . $key);
                    }
                    $switches[] = $value;
                }
            }
            if (count($switches) !== 1 || !isset($switches[0]->power_limit)) {
                throw new \InvalidArgumentException('Maximum power requires a single switch with a power limit');
            }
            $this->optionalNumber($switches[0], 'power_limit');
            $this->call('Switch.SetConfig', ['id' => $switches[0]->id, 'config' => ['power_limit' => $power]]);
            $config = $this->call('Shelly.GetConfig', []);
        }
        return (new RpcResponseMapper())->settings(
            $config,
            $this->call('Shelly.GetStatus', []),
            $this->call('Shelly.GetDeviceInfo', [])
        );
    }

    public function getStatus(StatusRequest $request): StatusResponse
    {
        return (new RpcResponseMapper())->status($this->call('Shelly.GetStatus', []));
    }

    public function getMeter(MeterRequest $request): MeterResponse
    {
        return (new RpcResponseMapper())->meterFromStatus(
            $this->call('Shelly.GetStatus', []),
            $request->getMeterIndex()
        );
    }

    public function getRelay(RelayRequest $request): RelayResponse
    {
        $id = $request->getRelayIndex();
        $turn = $request->getTurn();
        if ($turn === null && $request->getTimer() !== null) {
            throw new \InvalidArgumentException('A relay timer requires an on or off command');
        }
        if ($turn === RelayRequest::TURN_TOGGLE && $request->getTimer() !== null) {
            throw new \InvalidArgumentException('RPC switch toggle does not support a timer');
        }
        if ($turn === RelayRequest::TURN_TOGGLE) {
            $this->toggleSwitch($id);
        } elseif ($turn !== null) {
            $this->setSwitch($id, $turn === RelayRequest::TURN_ON, $request->getTimer());
        }
        return (new RpcResponseMapper())->relay($this->call('Switch.GetStatus', ['id' => $id]), $id);
    }

    public function getActions(SettingsActionsRequest $request): SettingsActionsResponse
    {
        $this->rejectUnsupported($request->getQueryParameters(), 'action updates or filters');
        return (new RpcResponseMapper())->actions($this->call('Webhook.List', []));
    }

    public function getSettingsLight(SettingsLightRequest $request): SettingsLightResponse
    {
        if ($request->getEffect() !== null || $request->getReset() !== null) {
            throw new \InvalidArgumentException('RPC light configuration does not support legacy effect or reset');
        }
        $id = $request->getLightIndex();
        $config = [];
        foreach (['auto_on' => $request->getAutoOn(), 'auto_off' => $request->getAutoOff()] as $name => $delay) {
            if ($delay !== null) {
                if ($delay < 0) {
                    throw new \InvalidArgumentException('Light timer delay must not be negative');
                }
                $config[$name] = $delay > 0;
                if ($delay > 0) {
                    $config[$name . '_delay'] = $delay;
                }
            }
        }
        if ($config !== []) {
            $this->callRpc('Light.SetConfig', ['id' => $id, 'config' => $config]);
        }
        $this->setLight($id, $request->getTurn(), null);
        $mapper = new RpcResponseMapper();
        return $mapper->lightSettings(
            $this->call('Light.GetConfig', ['id' => $id]),
            $this->call('Light.GetStatus', ['id' => $id]),
            $id
        );
    }

    public function getLight(LightRequest $request): LightResponse
    {
        $params = $request->getQueryParameters();
        unset($params['turn'], $params['brightness']);
        $this->rejectUnsupported($params, 'light parameters');
        $id = $request->getLightIndex();
        $brightness = $request->getBrightness();
        if ($brightness !== null && ($brightness < 0 || $brightness > 100)) {
            throw new \InvalidArgumentException('Light brightness must be between 0 and 100');
        }
        $this->setLight($id, $request->getTurn(), $brightness);
        return (new RpcResponseMapper())->light($this->call('Light.GetStatus', ['id' => $id]), $id);
    }

    private function setLight(int $id, ?string $turn, ?int $brightness): void
    {
        if ($turn === LightRequest::TURN_TOGGLE) {
            $this->callRpc('Light.Toggle', ['id' => $id]);
        }
        $params = ['id' => $id];
        if ($turn !== null && $turn !== LightRequest::TURN_TOGGLE) {
            $params['on'] = $turn === LightRequest::TURN_ON;
        }
        if ($brightness !== null) {
            $params['brightness'] = $brightness;
        }
        if (count($params) > 1) {
            $this->callRpc('Light.Set', $params);
        }
    }

    /** @param array<string, mixed> $parameters */
    private function rejectUnsupported(array $parameters, string $operation): void
    {
        if ($parameters !== []) {
            throw new \InvalidArgumentException('Unsupported RPC ' . $operation . ': ' . implode(', ', array_keys($parameters)));
        }
    }

    public function getDeviceName(): ?string
    {
        return $this->deviceName;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
