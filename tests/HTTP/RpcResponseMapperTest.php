<?php
declare(strict_types=1);

namespace ShellyClientTest\HTTP;

use PHPUnit\Framework\TestCase;
use ShellyClient\Model\Response\Rpc\RpcResponseMapper;

class RpcResponseMapperTest extends TestCase
{
    public function testMapsDeviceStatusAndIndexedComponents(): void
    {
        $fixture = $this->fixture('complete');
        $response = (new RpcResponseMapper())->status($fixture->status);

        self::assertSame('16:06', $response->getTime());
        self::assertSame(1650035219, $response->getUnixTime());
        self::assertSame('A8032ABE54DC', $response->getMac());
        self::assertSame(254744, $response->getRamTotal());
        self::assertSame(151560, $response->getRamFree());
        self::assertSame(458752, $response->getFsSize());
        self::assertSame(180224, $response->getFsFree());
        self::assertSame(11081, $response->getUptime());
        self::assertTrue($response->isHasUpdate());
        self::assertSame([0, 3], array_keys($response->getRelays()));
        self::assertSame([2], array_keys($response->getLights()));
        self::assertSame([0, 2, 4], array_keys($response->getMeters()));
        self::assertTrue($response->getRelay(0)->isOn());
        self::assertFalse($response->getRelay(3)->isOn());
        self::assertNull($response->getRelay(1));
        self::assertSame(55, $response->getLight(2)->getBrightness());
        self::assertSame(3.25, $response->getMeter(4)->getPower());
    }

    public function testMapsDeviceSettingsAndInfo(): void
    {
        $fixture = $this->fixture('complete');
        $response = (new RpcResponseMapper())->settings($fixture->config, $fixture->status, $fixture->info);

        self::assertSame('Office plug', $response->getName());
        self::assertSame('Europe/Berlin', $response->getTimezone());
        self::assertSame(52.52, $response->getLat());
        self::assertSame(13.405, $response->getLng());
        self::assertSame('16:06', $response->getTime());
        self::assertSame(1650035219, $response->getUnixtime());
        self::assertSame(2500, $response->getMaxPower());
        self::assertSame('S3PL-00112EU', $response->getDevice()->getType());
        self::assertSame('A8032ABE54DC', $response->getDevice()->getMac());
        self::assertSame('shellyplugsg3-a8032abe54dc', $response->getDevice()->getHostname());
        self::assertSame(3, $response->getDevice()->getNumOutputs());
        self::assertSame(3, $response->getDevice()->getNumMeters());
        self::assertSame([0, 3], array_keys($response->getRelays()));
        self::assertSame([2], array_keys($response->getLights()));
    }

    public function testMapsRelayLightAndLightSettings(): void
    {
        $fixture = $this->fixture('complete');
        $mapper = new RpcResponseMapper();
        $relay = $mapper->relay($fixture->status->{'switch:0'}, 0);
        self::assertTrue($relay->isOn());
        self::assertSame('http', $relay->getSource());
        self::assertTrue($relay->hasTimer());
        self::assertSame(1650035100, $relay->getTimerStarted());
        self::assertSame(120, $relay->getTimerDuration());
        self::assertTrue($relay->isOverpower());
        self::assertFalse($mapper->relay($fixture->status->{'switch:3'}, 3)->hasTimer());
        self::assertFalse($mapper->relay($fixture->status->{'switch:3'}, 3)->isOverpower());

        $light = $mapper->light($fixture->status->{'light:2'}, 2);
        self::assertTrue($light->isOn());
        self::assertTrue($light->isHasTimer());
        self::assertSame(1650035201, $light->getTimerStarted());
        self::assertSame(60, $light->getTimerDuration());
        self::assertSame(55, $light->getBrightness());

        $settings = $mapper->lightSettings($fixture->light_config, $fixture->status->{'light:2'}, 2);
        self::assertTrue($settings->isOn());
        self::assertSame(55, $settings->getBrightness());
        self::assertSame('last', $settings->getDefaultState());
        self::assertSame(31, $settings->getAutoOn());
        self::assertSame(0, $settings->getAutoOff());
    }

    public function testConvertsEnergyForEachSupportedMeterComponent(): void
    {
        $fixture = $this->fixture('complete');
        $mapper = new RpcResponseMapper();
        $switch = $mapper->meterFromStatus($fixture->status, 0);
        self::assertSame(12.5, $switch->getPower());
        self::assertSame(7407, $switch->getTotal());
        self::assertSame(1650035160, $switch->getTimestamp());
        self::assertEquals([60.0, 30.0, 0.0], $switch->getCounters());
        self::assertEqualsWithDelta(0.12345, $switch->getTotalInKilowattHours(), 0.000001);

        $light = $mapper->meterFromStatus($fixture->status, 2);
        self::assertSame(7.5, $light->getPower());
        self::assertSame(27, $light->getTotal());
        self::assertEquals([0.075, 0.12, 0.0], $light->getCounters());

        $pm = $mapper->meterFromStatus($fixture->status, 4);
        self::assertSame(3.25, $pm->getPower());
        self::assertSame(90, $pm->getTotal());
        self::assertEquals([6.0, 3.0, 1.5], $pm->getCounters());
    }

    public function testMapsRepresentableWebhooks(): void
    {
        $fixture = $this->fixture('complete');
        $actions = (new RpcResponseMapper())->actions($fixture->hooks)->getUrlActions();

        self::assertSame(0, $actions->getBtnOnUrl()->getIndex());
        self::assertTrue($actions->getBtnOnUrl()->isEnabled());
        self::assertSame(['http://example.test/input'], $actions->getBtnOnUrl()->getUrls());
        self::assertSame(1, $actions->getOutOnUrl()->getIndex());
        self::assertTrue($actions->getOutOnUrl()->isEnabled());
        self::assertSame(['http://example.test/on'], $actions->getOutOnUrl()->getUrls());
        self::assertSame(2, $actions->getOutOffUrl()->getIndex());
        self::assertFalse($actions->getOutOffUrl()->isEnabled());
        self::assertSame(['http://example.test/off'], $actions->getOutOffUrl()->getUrls());
    }

    public function testMapsMissingAndNullOptionalValuesWithoutInventingData(): void
    {
        $fixture = $this->fixture('minimal');
        $mapper = new RpcResponseMapper();
        $status = $mapper->status($fixture->status);
        self::assertFalse($status->isHasUpdate());
        self::assertSame([], $status->getMeters());
        self::assertSame([], $status->getLights());
        self::assertFalse($status->getRelay(0)->hasTimer());
        $settings = $mapper->settings($fixture->config, $fixture->status, $fixture->info);
        self::assertNull($settings->getName());
        self::assertNull($settings->getTimezone());
        self::assertSame(0, $settings->getDevice()->getNumMeters());
        $light = $mapper->lightSettings($fixture->light_config, $fixture->light_status, 2);
        self::assertSame('on', $light->getDefaultState());
        self::assertSame(0, $light->getAutoOn());
        self::assertFalse($light->isOn());
        $this->expectException(\Error::class);
        $light->getAutoOff();
    }

    public function testUnsyncedDeviceTimeRemainsUnavailable(): void
    {
        $fixture = $this->fixture('minimal');
        $status = (new RpcResponseMapper())->status($fixture->status);
        $this->expectException(\Error::class);
        $status->getTime();
    }

    public function testEmptyWebhookListLeavesLegacyActionsUnavailable(): void
    {
        $fixture = $this->fixture('minimal');
        $actions = (new RpcResponseMapper())->actions($fixture->hooks)->getUrlActions();
        $this->expectException(\Error::class);
        $actions->getOutOnUrl();
    }

    public static function invalidStatusCases(): array
    {
        return [
            'missing system' => ['missing-system', 'Missing system status'],
            'invalid system' => ['invalid-system', 'Invalid object: sys'],
            'invalid update object' => ['invalid-updates', 'Invalid object: available_updates'],
            'invalid component object' => ['invalid-component', 'Invalid component switch:0'],
            'wrong component id' => ['wrong-id', 'Invalid component id'],
            'invalid output' => ['invalid-output', 'Invalid component output'],
            'incomplete timer' => ['incomplete-timer', 'Incomplete component timer'],
            'invalid timer' => ['invalid-timer', 'Invalid numeric field: timer_duration'],
            'invalid errors array' => ['invalid-errors', 'Invalid array: errors'],
            'invalid error item' => ['invalid-error-item', 'Invalid array item: errors'],
            'invalid energy object' => ['invalid-energy', 'Invalid object: aenergy'],
            'invalid energy total' => ['invalid-total', 'Invalid numeric field: aenergy.total'],
            'invalid counters' => ['invalid-counters', 'Invalid aenergy.by_minute'],
            'invalid counter value' => ['invalid-counter-value', 'Invalid numeric field: aenergy.by_minute'],
            'invalid copied value' => ['invalid-power', 'Invalid field: apower'],
            'duplicate meter id' => ['duplicate-meter', 'Multiple meters share component id'],
        ];
    }

    /** @dataProvider invalidStatusCases */
    public function testRejectsMalformedStatus(string $case, string $message): void
    {
        $status = $this->fixture('complete')->status;
        $switch = $status->{'switch:0'};
        switch ($case) {
            case 'missing-system': unset($status->sys); break;
            case 'invalid-system': $status->sys = []; break;
            case 'invalid-updates': $status->sys->available_updates = []; break;
            case 'invalid-component': $status->{'switch:0'} = []; break;
            case 'wrong-id': $switch->id = 1; break;
            case 'invalid-output': $switch->output = 1; break;
            case 'incomplete-timer': unset($switch->timer_duration); break;
            case 'invalid-timer': $switch->timer_duration = '60'; break;
            case 'invalid-errors': $switch->errors = 'overpower'; break;
            case 'invalid-error-item': $switch->errors = [1]; break;
            case 'invalid-energy': $switch->aenergy = []; break;
            case 'invalid-total': $switch->aenergy->total = '123'; break;
            case 'invalid-counters': $switch->aenergy->by_minute = '100'; break;
            case 'invalid-counter-value': $switch->aenergy->by_minute = ['100']; break;
            case 'invalid-power': $switch->apower = '12.5'; break;
            case 'duplicate-meter': $status->{'pm1:0'} = (object) ['id' => 0, 'apower' => 1]; break;
            default: self::fail('Unknown test case: ' . $case);
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        (new RpcResponseMapper())->status($status);
    }

    public function testRejectsMissingAndAmbiguousMeters(): void
    {
        $fixture = $this->fixture('minimal');
        $mapper = new RpcResponseMapper();
        try {
            $mapper->meterFromStatus($fixture->status, 0);
            self::fail('An unmetered component must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('No unique power meter', $exception->getMessage());
        }
        $fixture = $this->fixture('complete');
        $fixture->status->{'pm1:0'} = (object) ['id' => 0, 'apower' => 1];
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('No unique power meter');
        $mapper->meterFromStatus($fixture->status, 0);
    }

    public function testRejectsWrongLightConfigurationId(): void
    {
        $fixture = $this->fixture('complete');
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid light configuration id');
        (new RpcResponseMapper())->lightSettings($fixture->light_config, $fixture->status->{'light:2'}, 1);
    }

    public static function invalidLightSettingsCases(): array
    {
        return [
            'invalid initial state' => ['initial-state', 'Invalid light initial_state'],
            'invalid auto on' => ['auto-on', 'Invalid light configuration auto_on'],
            'invalid delay' => ['delay', 'Invalid numeric field: auto_on_delay'],
            'wrong status id' => ['status-id', 'Invalid component id'],
            'missing output' => ['output', 'Invalid component output'],
        ];
    }

    /** @dataProvider invalidLightSettingsCases */
    public function testRejectsMalformedLightSettings(string $case, string $message): void
    {
        $fixture = $this->fixture('complete');
        $config = $fixture->light_config;
        $status = $fixture->status->{'light:2'};
        switch ($case) {
            case 'initial-state': $config->initial_state = 1; break;
            case 'auto-on': $config->auto_on = 'yes'; break;
            case 'delay': $config->auto_on_delay = '30'; break;
            case 'status-id': $status->id = 3; break;
            case 'output': unset($status->output); break;
            default: self::fail('Unknown test case: ' . $case);
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        (new RpcResponseMapper())->lightSettings($config, $status, 2);
    }

    public static function invalidSettingsCases(): array
    {
        return [
            'missing system' => ['missing-system', 'Missing system configuration'],
            'invalid name' => ['name', 'Invalid sys.device.name'],
            'invalid timezone' => ['timezone', 'Invalid sys.location.tz'],
            'invalid location' => ['location', 'Invalid object: location'],
            'invalid switch configuration' => ['switch', 'Invalid switch configuration: switch:0'],
            'invalid power limit' => ['power-limit', 'Invalid numeric field: power_limit'],
        ];
    }

    /** @dataProvider invalidSettingsCases */
    public function testRejectsMalformedSettings(string $case, string $message): void
    {
        $fixture = $this->fixture('complete');
        $config = $fixture->config;
        switch ($case) {
            case 'missing-system': unset($config->sys); break;
            case 'name': $config->sys->device->name = 1; break;
            case 'timezone': $config->sys->location->tz = false; break;
            case 'location': $config->sys->location = []; break;
            case 'switch': $config->{'switch:0'} = []; break;
            case 'power-limit': $config->{'switch:0'}->power_limit = '2500'; break;
            default: self::fail('Unknown test case: ' . $case);
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        (new RpcResponseMapper())->settings($config, $fixture->status, $fixture->info);
    }

    public static function invalidWebhookCases(): array
    {
        return [
            'missing hooks' => ['missing-hooks', 'Invalid Webhook.List response'],
            'invalid hook object' => ['hook-object', 'Invalid webhook'],
            'missing event' => ['event', 'Invalid webhook'],
            'invalid component' => ['component', 'Invalid webhook switch.on'],
            'invalid enabled' => ['enabled', 'Invalid webhook switch.on'],
            'invalid urls' => ['urls', 'Invalid array: urls'],
            'invalid url item' => ['url-item', 'Invalid array item: urls'],
        ];
    }

    /** @dataProvider invalidWebhookCases */
    public function testRejectsMalformedWebhooks(string $case, string $message): void
    {
        $hooks = $this->fixture('complete')->hooks;
        switch ($case) {
            case 'missing-hooks': unset($hooks->hooks); break;
            case 'hook-object': $hooks->hooks[1] = []; break;
            case 'event': unset($hooks->hooks[1]->event); break;
            case 'component': $hooks->hooks[1]->cid = '1'; break;
            case 'enabled': $hooks->hooks[1]->enable = 1; break;
            case 'urls': $hooks->hooks[1]->urls = 'http://example.test/'; break;
            case 'url-item': $hooks->hooks[1]->urls = [1]; break;
            default: self::fail('Unknown test case: ' . $case);
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        (new RpcResponseMapper())->actions($hooks);
    }

    public function testRejectsDuplicateWebhooks(): void
    {
        $fixture = $this->fixture('complete');
        $fixture->hooks->hooks[] = clone $fixture->hooks->hooks[1];
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Multiple webhooks');
        (new RpcResponseMapper())->actions($fixture->hooks);
    }

    private function fixture(string $name): \stdClass
    {
        $status = $this->rpcResult('Shelly.GetStatus');
        $config = $this->rpcResult('Shelly.GetConfig');
        $info = $this->rpcResult('Shelly.GetDeviceInfo');
        $lightConfig = $this->rpcResult('Light.GetConfig');
        $lightStatus = $this->rpcResult('Light.GetStatus');
        $hooks = $this->rpcResult('Webhook.List');

        if ($name === 'minimal') {
            $status->sys = (object) ['time' => null, 'unixtime' => null, 'available_updates' => (object) []];
            $status->{'switch:0'} = (object) ['id' => 0, 'source' => 'init', 'output' => false];
            $config->sys = (object) [
                'device' => (object) ['name' => null],
                'location' => (object) ['tz' => null, 'lat' => null, 'lon' => null],
            ];
            $config->{'switch:0'} = (object) ['id' => 0];
            $lightConfig->id = 2;
            $lightConfig->initial_state = 'on';
            $lightConfig->auto_on = false;
            $lightConfig->auto_off = true;
            unset($lightConfig->auto_off_delay);
            $lightStatus->id = 2;
            $lightStatus->output = false;
            $hooks->hooks = [];
        } elseif ($name === 'complete') {
            $status->sys->mac = 'A8032ABE54DC';
            $status->sys->available_updates = (object) ['stable' => (object) ['version' => '1.5.0']];
            $switch = $status->{'switch:0'};
            $switch->timer_started_at = 1650035100.4;
            $switch->timer_duration = 120;
            $switch->aenergy->total = 123.456;
            $switch->errors = ['overpower'];
            $status->{'switch:3'} = (object) ['id' => 3, 'source' => 'init', 'output' => false];
            $lightStatus->id = 2;
            $lightStatus->timer_duration = 60.2;
            $lightStatus->apower = 7.5;
            $lightStatus->aenergy = (object) [
                'total' => 0.456,
                'by_minute' => [1.25, 2, 0],
                'minute_ts' => 1650035200,
            ];
            $status->{'light:2'} = $lightStatus;
            $status->{'pm1:4'} = (object) [
                'id' => 4,
                'apower' => 3.25,
                'aenergy' => (object) ['total' => 1.5, 'by_minute' => [100, 50, 25], 'minute_ts' => 1650035160],
            ];
            $config->{'switch:0'}->power_limit = 2500.4;
            $info->id = 'shellyplugsg3-a8032abe54dc';
            $info->mac = 'A8032ABE54DC';
            $lightConfig->id = 2;
            $lightConfig->auto_on_delay = 30.6;
            $hooks->hooks[0]->cid = 1;
            $hooks->hooks[1]->cid = 2;
            array_unshift($hooks->hooks, (object) [
                'id' => 9,
                'cid' => 0,
                'event' => 'input.toggle_on',
                'enable' => true,
                'urls' => ['http://example.test/input'],
            ]);
            $hooks->hooks[] = (object) [
                'id' => 10,
                'cid' => 0,
                'event' => 'temperature.change',
                'enable' => true,
                'urls' => [],
            ];
        } else {
            self::fail('Unknown fixture scenario: ' . $name);
        }

        return (object) [
            'status' => $status,
            'config' => $config,
            'info' => $info,
            'light_config' => $lightConfig,
            'light_status' => $lightStatus,
            'hooks' => $hooks,
        ];
    }

    private function rpcResult(string $method): \stdClass
    {
        $contents = file_get_contents(__DIR__ . '/Fixtures/Rpc/' . $method . '.json');
        self::assertNotFalse($contents);
        $data = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $data);
        self::assertInstanceOf(\stdClass::class, $data->result);
        return $data->result;
    }
}
