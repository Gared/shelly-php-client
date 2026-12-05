<?php
declare(strict_types=1);

namespace ShellyClientTest\HTTP;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ShellyClient\HTTP\Client;
use ShellyClient\Model\Request\MeterRequest;
use ShellyClient\Model\Request\RelayRequest;

class ClientTest extends TestCase
{
    public function testGen1EndpointsRemainAvailable(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ison":true}'),
            new Response(200, [], '{"power":12.5}'),
        ]));
        $stack->push(Middleware::history($history));
        $http = new GuzzleClient(['base_uri' => 'http://device.local', 'handler' => $stack]);
        $client = new Client('http://device.local', null, $http);

        $request = (new RelayRequest())->setRelayIndex(0)->setTurn(RelayRequest::TURN_ON);
        $client->getRelay($request);
        self::assertSame(12.5, $client->getMeter(new MeterRequest())->getPower());
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('http://device.local/relay/0?turn=on', (string) $history[0]['request']->getUri());
        self::assertSame('GET', $history[1]['request']->getMethod());
        self::assertSame('http://device.local/meter/0', (string) $history[1]['request']->getUri());
    }
}
