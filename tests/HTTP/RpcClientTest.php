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

class RpcClientTest extends TestCase
{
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
