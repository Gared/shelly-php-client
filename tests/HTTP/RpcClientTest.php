<?php
declare(strict_types=1);

namespace ShellyClientTest\HTTP;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ShellyClient\Exception\RpcException;
use ShellyClient\HTTP\RpcClient;
use ShellyClient\Model\Request\LightRequest;
use ShellyClient\Model\Request\MeterRequest;
use ShellyClient\Model\Request\RelayRequest;
use ShellyClient\Model\Request\SettingsActionsRequest;
use ShellyClient\Model\Request\SettingsLightRequest;
use ShellyClient\Model\Request\SettingsRequest;
use ShellyClient\Model\Request\StatusRequest;

class RpcClientTest extends TestCase
{
    public function testRpcMethodFixtures(): void
    {
        $methods = [
            'Shelly.GetConfig', 'Switch.SetConfig', 'Shelly.GetConfig',
            'Shelly.GetStatus', 'Shelly.GetDeviceInfo',
            'Shelly.GetStatus', 'Shelly.GetStatus',
            'Switch.Set', 'Switch.Toggle', 'Switch.GetStatus', 'Switch.GetStatus',
            'Light.Set', 'Light.GetStatus',
            'Light.SetConfig', 'Light.Toggle', 'Light.GetConfig', 'Light.GetStatus',
            'Webhook.List',
        ];
        $responses = [];
        foreach ($methods as $method) {
            $body = file_get_contents(__DIR__ . '/Fixtures/Rpc/' . $method . '.json');
            self::assertNotFalse($body, 'Missing fixture for ' . $method);
            $responses[] = new Response(200, ['Content-Type' => 'application/json'], $body);
        }
        $history = [];
        $client = $this->createClient($responses, $history);

        $settingsRequest = new SettingsRequest();
        $settingsRequest->setMaxPower(2500);
        $settings = $client->getSettings($settingsRequest);
        self::assertSame('Office plug', $settings->getName());
        self::assertSame('S3PL-00112EU', $settings->getDevice()->getType());
        self::assertSame(2500, $settings->getMaxPower());
        self::assertSame('16:06', $client->getStatus(new StatusRequest())->getTime());
        self::assertSame(12.5, $client->getMeter(new MeterRequest())->getPower());
        self::assertFalse($client->setSwitch(0, true)->wasOn());
        self::assertTrue($client->toggleSwitch(0)->wasOn());
        self::assertSame(123.4, $client->getSwitchStatus(0)->getTotalEnergy());
        self::assertTrue($client->getRelay(new RelayRequest())->isOn());
        $light = new LightRequest();
        $light->setBrightness(55);
        self::assertSame(55, $client->getLight($light)->getBrightness());
        $lightSettings = (new SettingsLightRequest())->setAutoOn(30)->setTurn('toggle');
        self::assertSame(30, $client->getSettingsLight($lightSettings)->getAutoOn());
        self::assertSame(['http://example.test/on'], $client->getActions(new SettingsActionsRequest())
            ->getUrlActions()->getOutOnUrl()->getUrls());

        self::assertCount(count($methods), $history);
        foreach ($methods as $index => $method) {
            $request = $history[$index]['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame('http://device.local/rpc', (string) $request->getUri());
            $frame = json_decode((string) $request->getBody(), false, 512, JSON_THROW_ON_ERROR);
            self::assertSame($method, $frame->method);
        }
    }

    public function testDeviceStatusAndSettingsUseRpc(): void
    {
        $history = [];
        $status = '{"sys":{"time":"12:34","unixtime":1700000000,"mac":"AABB","ram_size":200,"ram_free":100,"fs_size":80,"fs_free":40,"uptime":20},"switch:0":{"id":0,"source":"http","output":true,"apower":12.5,"aenergy":{"total":123.4,"by_minute":[1000,500,0],"minute_ts":1700000000}}}';
        $config = '{"sys":{"device":{"name":"Plug"},"location":{"tz":"Europe/Berlin","lat":52.5,"lon":13.4}},"switch:0":{"id":0,"power_limit":2500}}';
        $info = '{"id":"shellyplugsg3-aabb","mac":"AABB","model":"S3PL-00112EU","gen":3}';
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":' . $status . '}'),
            new Response(200, [], '{"id":1,"result":' . $config . '}'),
            new Response(200, [], '{"id":1,"result":' . $status . '}'),
            new Response(200, [], '{"id":1,"result":' . $info . '}'),
            new Response(200, [], '{"id":1,"result":' . $status . '}'),
        ], $history);

        $actual = $client->getStatus(new StatusRequest());
        self::assertSame('12:34', $actual->getTime());
        self::assertSame(200, $actual->getRamTotal());
        self::assertTrue($actual->getRelay()->isOn());
        self::assertSame(12.5, $actual->getMeter()->getPower());
        self::assertSame(7404, $actual->getMeter()->getTotal());
        self::assertEqualsWithDelta(0.1234, $actual->getMeter()->getTotalInKilowattHours(), 0.000001);
        self::assertEquals([60.0, 30.0, 0.0], $actual->getMeter()->getCounters());

        $settings = $client->getSettings(new SettingsRequest());
        self::assertSame('Plug', $settings->getName());
        self::assertSame('Europe/Berlin', $settings->getTimezone());
        self::assertSame(52.5, $settings->getLat());
        self::assertSame(2500, $settings->getMaxPower());
        self::assertSame('S3PL-00112EU', $settings->getDevice()->getType());
        self::assertSame(1, $settings->getDevice()->getNumMeters());
        self::assertTrue($settings->getRelays()[0]->isOn());
        self::assertSame(12.5, $client->getMeter(new MeterRequest())->getPower());
        $this->assertRpcRequests($history, [
            ['Shelly.GetStatus', []], ['Shelly.GetConfig', []], ['Shelly.GetStatus', []],
            ['Shelly.GetDeviceInfo', []], ['Shelly.GetStatus', []],
        ]);
    }

    public function testRelayAndLightCommandsUseRpc(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"was_on":false}}'),
            new Response(200, [], '{"id":1,"result":{"id":1,"output":true,"source":"http"}}'),
            new Response(200, [], '{"id":1,"result":null}'),
            new Response(200, [], '{"id":1,"result":{"id":2,"output":true,"brightness":50}}'),
            new Response(200, [], '{"id":1,"result":null}'),
            new Response(200, [], '{"id":1,"result":null}'),
            new Response(200, [], '{"id":1,"result":{"id":2,"initial_state":"restore_last","auto_on":true,"auto_on_delay":30,"auto_off":false}}'),
            new Response(200, [], '{"id":1,"result":{"id":2,"output":false,"brightness":25}}'),
        ], $history);
        $relayRequest = (new RelayRequest())->setRelayIndex(1)->setTurn(RelayRequest::TURN_ON)->setTimer(5);
        $relay = $client->getRelay($relayRequest);
        self::assertTrue($relay->isOn());
        self::assertFalse($relay->hasTimer());
        self::assertFalse($relay->isOverpower());
        $lightRequest = (new LightRequest())->setLightIndex(2)->setTurn(LightRequest::TURN_ON);
        $lightRequest->setBrightness(50);
        $light = $client->getLight($lightRequest);
        self::assertTrue($light->isOn());
        self::assertSame(50, $light->getBrightness());
        $settingsRequest = (new SettingsLightRequest())->setLightIndex(2)->setAutoOn(30)->setAutoOff(0)->setTurn('toggle');
        $settings = $client->getSettingsLight($settingsRequest);
        self::assertFalse($settings->isOn());
        self::assertSame(30, $settings->getAutoOn());
        self::assertSame(0, $settings->getAutoOff());
        self::assertSame('last', $settings->getDefaultState());
        $this->assertRpcRequests($history, [
            ['Switch.Set', ['id' => 1, 'on' => true, 'toggle_after' => 5]],
            ['Switch.GetStatus', ['id' => 1]],
            ['Light.Set', ['id' => 2, 'on' => true, 'brightness' => 50]],
            ['Light.GetStatus', ['id' => 2]],
            ['Light.SetConfig', ['id' => 2, 'config' => ['auto_on' => true, 'auto_on_delay' => 30, 'auto_off' => false]]],
            ['Light.Toggle', ['id' => 2]],
            ['Light.GetConfig', ['id' => 2]],
            ['Light.GetStatus', ['id' => 2]],
        ]);
    }

    public function testSingleSwitchPowerLimitCanBeUpdated(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"sys":{},"switch:2":{"id":2,"power_limit":2400}}}'),
            new Response(200, [], '{"id":1,"result":{"restart_required":false}}'),
            new Response(200, [], '{"id":1,"result":{"sys":{},"switch:2":{"id":2,"power_limit":1800}}}'),
            new Response(200, [], '{"id":1,"result":{"sys":{},"switch:2":{"id":2,"source":"init","output":false}}}'),
            new Response(200, [], '{"id":1,"result":{"id":"plug","model":"plug","mac":"AA"}}'),
        ], $history);
        $request = new SettingsRequest();
        $request->setMaxPower(1800);
        self::assertSame(1800, $client->getSettings($request)->getMaxPower());
        $this->assertRpcRequests($history, [
            ['Shelly.GetConfig', []],
            ['Switch.SetConfig', ['id' => 2, 'config' => ['power_limit' => 1800]]],
            ['Shelly.GetConfig', []], ['Shelly.GetStatus', []], ['Shelly.GetDeviceInfo', []],
        ]);
    }

    public function testPowerLimitUpdateRejectsMultipleSwitches(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"sys":{},"switch:0":{"id":0,"power_limit":100},"switch:1":{"id":1,"power_limit":100}}}'),
        ], $history);
        $request = new SettingsRequest();
        $request->setMaxPower(100);
        try {
            $client->getSettings($request);
            self::fail('Ambiguous power limit must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('single switch', $exception->getMessage());
        }
        $this->assertRpcRequests($history, [['Shelly.GetConfig', []]]);
    }

    public function testActionsAndIndependentMeterUseRpc(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"hooks":[{"id":7,"cid":2,"event":"switch.on","enable":true,"urls":["http://example.test/"]}],"rev":1}}'),
            new Response(200, [], '{"id":1,"result":{"pm1:2":{"id":2,"apower":17.5,"aenergy":{"total":1.5}}}}'),
        ], $history);
        $action = $client->getActions(new SettingsActionsRequest())->getUrlActions()->getOutOnUrl();
        self::assertSame(2, $action->getIndex());
        self::assertTrue($action->isEnabled());
        self::assertSame(['http://example.test/'], $action->getUrls());
        self::assertSame(17.5, $client->getMeter((new MeterRequest())->setMeterIndex(2))->getPower());
        $this->assertRpcRequests($history, [['Webhook.List', []], ['Shelly.GetStatus', []]]);
    }

    public function testUnsupportedParametersAreRejectedBeforeRequests(): void
    {
        $history = [];
        $client = $this->createClient([], $history);
        $request = new SettingsRequest();
        $request->setLedPowerDisable(true);
        try {
            $client->getSettings($request);
            self::fail('Unsupported settings must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('led_power_disable', $exception->getMessage());
        }
        $request = (new LightRequest())->setTurn('on')->setRed(1);
        try {
            $client->getLight($request);
            self::fail('Unsupported light fields must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('red', $exception->getMessage());
        }
        try {
            $client->getActions((new SettingsActionsRequest())->setEnabled(true));
            self::fail('Unsupported webhook updates must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('enabled', $exception->getMessage());
        }
        try {
            $client->getSettingsLight((new SettingsLightRequest())->setAutoOn(30)->setEffect(1));
            self::fail('Unsupported light settings must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('effect', $exception->getMessage());
        }
        try {
            $client->getRelay((new RelayRequest())->setTurn('toggle')->setTimer(5));
            self::fail('A toggle timer must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('timer', $exception->getMessage());
        }
        self::assertCount(0, $history);
    }

    public function testUnavailableFieldsAreNotFabricated(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"sys":{"time":null,"unixtime":null},"switch:0":{"id":0,"output":false,"source":"init"}}}'),
        ], $history);
        $status = $client->getStatus(new StatusRequest());
        self::assertFalse($status->getRelay()->isOn());
        self::assertSame([], $status->getMeters());
        $this->expectException(\Error::class);
        $status->getTime();
    }

    public function testAmbiguousMetersAreRejected(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"switch:0":{"id":0,"output":true,"apower":1},"pm1:0":{"id":0,"apower":2}}}'),
        ], $history);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('No unique power meter');
        $client->getMeter(new MeterRequest());
    }

    public function testMultipleMatchingWebhooksAreRejected(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"hooks":[{"id":1,"cid":0,"event":"switch.on","enable":true,"urls":[]},{"id":2,"cid":0,"event":"switch.on","enable":false,"urls":[]}]}}'),
        ], $history);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Multiple webhooks');
        $client->getActions(new SettingsActionsRequest());
    }

    public function testInvalidStatusDoesNotProducePartialResponse(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"sys":{},"switch:0":{"id":0,"output":"on"}}}'),
        ], $history);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid component output');
        $client->getStatus(new StatusRequest());
    }

    public function testSwitchCommandsAndStatus(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"was_on":false}}'),
            new Response(200, [], '{"id":1,"result":{"was_on":true}}'),
            new Response(200, [], '{"id":1,"result":{"was_on":false}}'),
            new Response(200, [], '{"id":1,"result":{"id":0,"source":"http","output":true,"apower":12.5,"voltage":230,"current":0.1,"aenergy":{"total":123.4,"by_minute":[1,2,3]}}}'),
        ], $history);

        self::assertFalse($client->setSwitch(0, true)->wasOn());
        self::assertTrue($client->setSwitch(0, false, 10.5)->wasOn());
        self::assertFalse($client->toggleSwitch(0)->wasOn());
        $status = $client->getSwitchStatus(0);
        self::assertSame(0, $status->getId());
        self::assertSame('http', $status->getSource());
        self::assertTrue($status->isOn());
        self::assertSame(12.5, $status->getPower());
        self::assertSame(230.0, $status->getVoltage());
        self::assertSame(0.1, $status->getCurrent());
        self::assertSame(123.4, $status->getTotalEnergy());

        $expected = [
            ['Switch.Set', ['id' => 0, 'on' => true]],
            ['Switch.Set', ['id' => 0, 'on' => false, 'toggle_after' => 10.5]],
            ['Switch.Toggle', ['id' => 0]],
            ['Switch.GetStatus', ['id' => 0]],
        ];
        foreach ($expected as $index => [$method, $params]) {
            $request = $history[$index]['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame('http://device.local/rpc', (string) $request->getUri());
            self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
            self::assertEquals([
                'id' => 1,
                'src' => 'shelly-php-client',
                'method' => $method,
                'params' => $params,
            ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testStatusWithoutMetering(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"result":{"id":2,"source":"init","output":false,"apower":null}}'),
        ], $history);

        $status = $client->getSwitchStatus(2);
        self::assertFalse($status->isOn());
        self::assertNull($status->getPower());
        self::assertNull($status->getVoltage());
        self::assertNull($status->getCurrent());
        self::assertNull($status->getTotalEnergy());
    }

    public function testRpcError(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(200, [], '{"id":1,"error":{"code":-105,"message":"Bad id=12"}}'),
        ], $history);

        $this->expectException(RpcException::class);
        $this->expectExceptionCode(-105);
        $this->expectExceptionMessage('Bad id=12');
        $client->getSwitchStatus(12);
    }

    public static function invalidResponses(): array
    {
        return [
            'invalid json' => ['not json'],
            'wrong id' => ['{"id":2,"result":{"was_on":false}}'],
            'missing id' => ['{"result":{"was_on":false}}'],
            'both result and error' => ['{"id":1,"result":{"was_on":false},"error":{"code":1,"message":"error"}}'],
            'neither result nor error' => ['{"id":1}'],
            'invalid error' => ['{"id":1,"error":{"code":"1","message":"error"}}'],
            'invalid result' => ['{"id":1,"result":[]}'],
            'missing was_on' => ['{"id":1,"result":{}}'],
            'invalid was_on' => ['{"id":1,"result":{"was_on":"false"}}'],
        ];
    }

    /**
     * @dataProvider invalidResponses
     */
    public function testInvalidCommandResponses(string $body): void
    {
        $history = [];
        $client = $this->createClient([new Response(200, [], $body)], $history);
        $this->expectException(\UnexpectedValueException::class);
        $client->toggleSwitch(0);
    }

    public static function invalidStatuses(): array
    {
        return [
            'wrong component id' => ['{"id":1,"source":"http","output":true}'],
            'missing output' => ['{"id":0,"source":"http"}'],
            'invalid output' => ['{"id":0,"source":"http","output":1}'],
            'invalid power' => ['{"id":0,"source":"http","output":true,"apower":"12"}'],
            'invalid energy' => ['{"id":0,"source":"http","output":true,"aenergy":[]}'],
            'missing energy total' => ['{"id":0,"source":"http","output":true,"aenergy":{}}'],
            'invalid energy total' => ['{"id":0,"source":"http","output":true,"aenergy":{"total":"12"}}'],
        ];
    }

    /**
     * @dataProvider invalidStatuses
     */
    public function testInvalidStatus(string $result): void
    {
        $history = [];
        $client = $this->createClient([new Response(200, [], '{"id":1,"result":' . $result . '}')], $history);
        $this->expectException(\UnexpectedValueException::class);
        $client->getSwitchStatus(0);
    }

    public function testHttpFailureIsNotTreatedAsSuccess(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(401, [], '{"id":1,"result":{"was_on":false}}'),
        ], $history, false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('401');
        $client->toggleSwitch(0);
    }

    public function testHttpFailureDuringMeterRequest(): void
    {
        $history = [];
        $client = $this->createClient([
            new Response(404, [], 'Not Found'),
        ], $history, false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('404');
        $client->getMeter(new MeterRequest());
    }

    /**
     * @param array<mixed> $history
     * @param array<mixed> $expected
     */
    private function assertRpcRequests(array $history, array $expected): void
    {
        self::assertCount(count($expected), $history);
        foreach ($expected as $index => [$method, $params]) {
            $request = $history[$index]['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame('http://device.local/rpc', (string) $request->getUri());
            $frame = json_decode((string) $request->getBody(), false, 512, JSON_THROW_ON_ERROR);
            self::assertSame($method, $frame->method);
            self::assertEquals(json_decode(json_encode((object) $params, JSON_THROW_ON_ERROR)), $frame->params);
        }
    }

    /**
     * @param Response[] $responses
     * @param array<mixed> $history
     */
    private function createClient(array $responses, array &$history, bool $httpErrors = true): RpcClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        // Guzzle's history parameter also permits ArrayAccess, but this helper requires an array.
        $container = &$history;
        $stack->push(Middleware::history($container));
        $http = new Client([
            'base_uri' => 'http://device.local',
            'handler' => $stack,
            'http_errors' => $httpErrors,
        ]);

        return new RpcClient('http://device.local', $http);
    }
}
