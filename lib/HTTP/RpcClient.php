<?php
declare(strict_types=1);

namespace ShellyClient\HTTP;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\RequestOptions;
use ShellyClient\Exception\RpcException;
use ShellyClient\Model\Response\Rpc\SwitchSetResponse;
use ShellyClient\Model\Response\Rpc\SwitchStatusResponse;

class RpcClient
{
    private ClientInterface $httpClient;

    public function __construct(string $baseUrl, ?ClientInterface $client = null)
    {
        $this->httpClient = $client ?? new GuzzleClient([
            'base_uri' => $baseUrl,
            RequestOptions::TIMEOUT => 5,
            RequestOptions::CONNECT_TIMEOUT => 5,
        ]);
    }

    public function getHttpClient(): ClientInterface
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
     * @param array<string, int|float|bool> $params
     */
    private function call(string $method, array $params): \stdClass
    {
        $response = $this->httpClient->request('POST', '/rpc', [
            RequestOptions::JSON => [
                'id' => 1,
                'src' => 'shelly-php-client',
                'method' => $method,
                'params' => $params,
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
        if (!$frame->result instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid RPC result');
        }

        return $frame->result;
    }
}
