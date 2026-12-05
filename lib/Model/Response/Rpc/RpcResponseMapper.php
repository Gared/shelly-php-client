<?php
declare(strict_types=1);

namespace ShellyClient\Model\Response\Rpc;

use ShellyClient\Model\Response\Action;
use ShellyClient\Model\Response\Device;
use ShellyClient\Model\Response\LightResponse;
use ShellyClient\Model\Response\MeterResponse;
use ShellyClient\Model\Response\RelayResponse;
use ShellyClient\Model\Response\SettingsActionsResponse;
use ShellyClient\Model\Response\SettingsLightResponse;
use ShellyClient\Model\Response\SettingsResponse;
use ShellyClient\Model\Response\StatusResponse;
use ShellyClient\Model\Response\UrlActions;

/** Maps only fields with a meaningful Gen1 equivalent. */
final class RpcResponseMapper
{
    public function status(\stdClass $status): StatusResponse
    {
        $response = new StatusResponse();
        $sys = $this->object($status, 'sys');
        if ($sys === null) {
            throw new \UnexpectedValueException('Missing system status');
        }
        $this->copy($sys, $response, [
            'time' => 'setTime', 'unixtime' => 'setUnixTime', 'mac' => 'setMac',
            'ram_size' => 'setRamTotal', 'ram_free' => 'setRamFree',
            'fs_size' => 'setFsSize', 'fs_free' => 'setFsFree', 'uptime' => 'setUptime',
        ]);
        $updates = $this->object($sys, 'available_updates');
        if ($updates !== null) {
            $response->setHasUpdate(count(get_object_vars($updates)) > 0);
        }
        [$relays, $lights, $meters] = $this->components($status);
        $response->setRelays($relays);
        $response->setLights($lights);
        $response->setMeters($meters);
        return $response;
    }

    public function settings(\stdClass $config, \stdClass $status, \stdClass $info): SettingsResponse
    {
        $response = new SettingsResponse();
        $sys = $this->object($config, 'sys');
        if ($sys === null) {
            throw new \UnexpectedValueException('Missing system configuration');
        }
        $deviceConfig = $this->object($sys, 'device');
        if ($deviceConfig !== null && property_exists($deviceConfig, 'name')) {
            if ($deviceConfig->name !== null && !is_string($deviceConfig->name)) {
                throw new \UnexpectedValueException('Invalid sys.device.name');
            }
            $response->setName($deviceConfig->name);
        }
        $location = $this->object($sys, 'location');
        if ($location !== null) {
            if (property_exists($location, 'tz')) {
                if ($location->tz !== null && !is_string($location->tz)) {
                    throw new \UnexpectedValueException('Invalid sys.location.tz');
                }
                $response->setTimezone($location->tz);
            }
            $this->copy($location, $response, ['lat' => 'setLat', 'lon' => 'setLng']);
        }
        $sysStatus = $this->object($status, 'sys');
        if ($sysStatus !== null) {
            $this->copy($sysStatus, $response, ['time' => 'setTime', 'unixtime' => 'setUnixtime']);
        }
        [$relays, $lights, $meters] = $this->components($status);
        $response->setRelays($relays);
        $response->setLights($lights);

        $device = new Device();
        $this->copy($info, $device, ['model' => 'setType', 'mac' => 'setMac', 'id' => 'setHostname']);
        $device->setNumOutputs(count($relays) + count($lights));
        $device->setNumMeters(count($meters));
        $response->setDevice($device);

        $switchConfigs = [];
        foreach (get_object_vars($config) as $key => $value) {
            if (preg_match('/^switch:\d+$/', $key) === 1) {
                if (!$value instanceof \stdClass) {
                    throw new \UnexpectedValueException('Invalid switch configuration: ' . $key);
                }
                $switchConfigs[] = $value;
            }
        }
        if (count($switchConfigs) === 1 && isset($switchConfigs[0]->power_limit)) {
            $response->setMaxPower($this->integer($switchConfigs[0]->power_limit, 'power_limit'));
        }
        return $response;
    }

    public function relay(\stdClass $status, int $id): RelayResponse
    {
        $this->component($status, $id);
        $response = new RelayResponse();
        $this->copy($status, $response, ['output' => 'setIsOn', 'source' => 'setSource']);
        $this->timer($status, $response);
        $errors = isset($status->errors) ? $this->stringArray($status->errors, 'errors') : [];
        $response->setOverpower(in_array('overpower', $errors, true));
        return $response;
    }

    public function light(\stdClass $status, int $id): LightResponse
    {
        $this->component($status, $id);
        $response = new LightResponse();
        $this->copy($status, $response, ['output' => 'setIsOn', 'brightness' => 'setBrightness']);
        $this->timer($status, $response);
        return $response;
    }

    public function lightSettings(\stdClass $config, \stdClass $status, int $id): SettingsLightResponse
    {
        if (!isset($config->id) || !is_int($config->id) || $config->id !== $id) {
            throw new \UnexpectedValueException('Invalid light configuration id');
        }
        $this->component($status, $id);
        $response = new SettingsLightResponse();
        $this->copy($status, $response, ['output' => 'setIson', 'brightness' => 'setBrightness']);
        if (isset($config->initial_state)) {
            if (!is_string($config->initial_state)) {
                throw new \UnexpectedValueException('Invalid light initial_state');
            }
            $response->setDefaultState($config->initial_state === 'restore_last' ? 'last' : $config->initial_state);
        }
        foreach (['auto_on', 'auto_off'] as $name) {
            if (isset($config->$name)) {
                if (!is_bool($config->$name)) {
                    throw new \UnexpectedValueException('Invalid light configuration ' . $name);
                }
                if (!$config->$name) {
                    $this->setLightDelay($response, $name, 0);
                } elseif (isset($config->{$name . '_delay'})) {
                    $delay = $this->integer($config->{$name . '_delay'}, $name . '_delay');
                    $this->setLightDelay($response, $name, $delay);
                }
            }
        }
        return $response;
    }

    public function meterFromStatus(\stdClass $status, int $id): MeterResponse
    {
        $matches = [];
        foreach (['switch', 'light', 'pm1'] as $type) {
            $component = $this->object($status, $type . ':' . $id);
            if ($component !== null && (isset($component->apower) || isset($component->aenergy))) {
                $matches[] = $component;
            }
        }
        if (count($matches) !== 1) {
            throw new \UnexpectedValueException('No unique power meter for component id ' . $id);
        }
        $this->componentId($matches[0], $id);
        return $this->meter($matches[0]);
    }

    public function actions(\stdClass $result): SettingsActionsResponse
    {
        if (!isset($result->hooks) || !is_array($result->hooks)) {
            throw new \UnexpectedValueException('Invalid Webhook.List response');
        }
        $urls = new UrlActions();
        $used = [];
        $events = ['input.toggle_on' => 'setBtnOnUrl', 'switch.on' => 'setOutOnUrl', 'switch.off' => 'setOutOffUrl'];
        foreach ($result->hooks as $hook) {
            if (!$hook instanceof \stdClass || !isset($hook->event) || !is_string($hook->event)) {
                throw new \UnexpectedValueException('Invalid webhook');
            }
            if (!isset($events[$hook->event])) {
                continue;
            }
            if (!isset($hook->cid, $hook->enable, $hook->urls) || !is_int($hook->cid)
                || !is_bool($hook->enable)) {
                throw new \UnexpectedValueException('Invalid webhook ' . $hook->event);
            }
            $setter = $events[$hook->event];
            if (isset($used[$setter])) {
                throw new \UnexpectedValueException('Multiple webhooks cannot be represented as ' . $hook->event);
            }
            $used[$setter] = true;
            $action = new Action();
            $action->setIndex($hook->cid);
            $action->setEnabled($hook->enable);
            $action->setUrls($this->stringArray($hook->urls, 'urls'));
            if ($setter === 'setBtnOnUrl') {
                $urls->setBtnOnUrl($action);
            } elseif ($setter === 'setOutOnUrl') {
                $urls->setOutOnUrl($action);
            } else {
                $urls->setOutOffUrl($action);
            }
        }
        $response = new SettingsActionsResponse();
        $response->setUrlActions($urls);
        return $response;
    }

    /**
     * @return array{array<int, RelayResponse>, array<int, LightResponse>, array<int, MeterResponse>}
     */
    private function components(\stdClass $status): array
    {
        $relays = $lights = $meters = [];
        foreach (get_object_vars($status) as $key => $component) {
            if (preg_match('/^(switch|light|pm1):(\d+)$/', $key, $matches) !== 1) {
                continue;
            }
            if (!$component instanceof \stdClass) {
                throw new \UnexpectedValueException('Invalid component ' . $key);
            }
            $id = (int) $matches[2];
            $this->componentId($component, $id);
            if ($matches[1] === 'switch') {
                $relays[$id] = $this->relay($component, $id);
            } elseif ($matches[1] === 'light') {
                $lights[$id] = $this->light($component, $id);
            }
            if (isset($component->apower) || isset($component->aenergy)) {
                if (isset($meters[$id])) {
                    throw new \UnexpectedValueException('Multiple meters share component id ' . $id);
                }
                $meters[$id] = $this->meter($component);
            }
        }
        ksort($relays);
        ksort($lights);
        ksort($meters);
        return [$relays, $lights, $meters];
    }

    private function meter(\stdClass $status): MeterResponse
    {
        $response = new MeterResponse();
        $this->copy($status, $response, ['apower' => 'setPower']);
        $energy = $this->object($status, 'aenergy');
        if ($energy !== null) {
            if (isset($energy->total)) {
                $response->setTotal((int) round($this->number($energy->total, 'aenergy.total') * 60));
            }
            if (isset($energy->minute_ts)) {
                $response->setTimestamp($this->integer($energy->minute_ts, 'aenergy.minute_ts'));
            }
            if (isset($energy->by_minute)) {
                if (!is_array($energy->by_minute)) {
                    throw new \UnexpectedValueException('Invalid aenergy.by_minute');
                }
                $counters = [];
                foreach ($energy->by_minute as $value) {
                    $counters[] = $this->number($value, 'aenergy.by_minute') * 0.06;
                }
                $response->setCounters($counters);
            }
        }
        return $response;
    }

    private function component(\stdClass $status, int $id): void
    {
        $this->componentId($status, $id);
        if (!isset($status->output) || !is_bool($status->output)) {
            throw new \UnexpectedValueException('Invalid component output');
        }
    }

    private function componentId(\stdClass $status, int $id): void
    {
        if (!isset($status->id) || !is_int($status->id) || $status->id !== $id) {
            throw new \UnexpectedValueException('Invalid component id');
        }
    }

    private function timer(\stdClass $status, RelayResponse|LightResponse $response): void
    {
        $started = isset($status->timer_started_at);
        $duration = isset($status->timer_duration);
        if ($started !== $duration) {
            throw new \UnexpectedValueException('Incomplete component timer');
        }

        $response->setHasTimer($started);
        if ($started) {
            $response->setTimerStarted($this->integer($status->timer_started_at, 'timer_started_at'));
            $response->setTimerDuration($this->integer($status->timer_duration, 'timer_duration'));
        }
    }

    private function setLightDelay(SettingsLightResponse $response, string $name, int $delay): void
    {
        if ($name === 'auto_on') {
            $response->setAutoOn($delay);
        } else {
            $response->setAutoOff($delay);
        }
    }

    private function object(\stdClass $object, string $key): ?\stdClass
    {
        if (!isset($object->$key)) {
            return null;
        }
        if (!$object->$key instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid object: ' . $key);
        }
        return $object->$key;
    }

    /** @param array<string, string> $fields */
    private function copy(\stdClass $source, object $target, array $fields): void
    {
        foreach ($fields as $field => $setter) {
            if (isset($source->$field)) {
                try {
                    // Field-to-setter mappings are defined locally by the mapper.
                    // @phpstan-ignore method.dynamicName
                    $target->$setter($source->$field);
                } catch (\TypeError $exception) {
                    throw new \UnexpectedValueException('Invalid field: ' . $field, 0, $exception);
                }
            }
        }
    }

    private function number(mixed $value, string $field): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new \UnexpectedValueException('Invalid numeric field: ' . $field);
        }
        return (float) $value;
    }

    private function integer(mixed $value, string $field): int
    {
        return (int) round($this->number($value, $field));
    }

    /** @return string[] */
    private function stringArray(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException('Invalid array: ' . $field);
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new \UnexpectedValueException('Invalid array item: ' . $field);
            }
        }
        return $value;
    }
}
