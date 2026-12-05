# shelly-php-client 

You can use this library to access the HTTP API of a Shelly device.
You can find the official API documentation [here](https://shelly-api-docs.shelly.cloud). 

## Installation

Use composer
```gitattributes
composer require gared/shelly-php-client
```

## Getting started

### Configure client

```php
$client = new \ShellyClient\HTTP\Client('http://192.168.1.10');
```

If you have configured login credentials you have to create the client like this:
```php
$client = new \ShellyClient\HTTP\Client('http://shellyuser:secret@192.168.1.10');
```

### Get current power usage

```php
$meter = $client->getMeter(new \ShellyClient\Model\Request\MeterRequest());
$power = $meter->getPower();
echo "Current power usage: " . $power;
```

### Power shelly plug "on"

```php
$client->getRelay(0, \ShellyClient\Model\Request\RelayRequest::TURN_ON);
```


### Full example

```php
// Create new client for one device
$clientLightA = new \ShellyClient\HTTP\Client('http://192.168.1.10', 'ShellyDeviceLightA');
$clientLightB = new \ShellyClient\HTTP\Client('http://192.168.1.20', 'ShellyDeviceLightB');

// Switch device on and get relay data
$relayRequest = new \ShellyClient\Model\Request\RelayRequest();
$relayRequest->setRelayIndex(0);
$relayRequest->setTurn(\ShellyClient\Model\Request\RelayRequest::TURN_ON);
$relay = $clientLightA->getRelay($relayRequest);
// check if timer has been set
if ($relay->hasTimer()) {
    // do something
}

$meter = $clientLightA->getMeter(new \ShellyClient\Model\Request\MeterRequest());
// Get total power consumption in kW/h
$kilowattHours = $meter->getTotalInKilowattHours();
// Get last three watt per minute power consumption values
$counters = $meter->getCounters();

// Parallel call informations from device B
$power = $clientLightB->getMeter(new \ShellyClient\Model\Request\MeterRequest())->getPower();
// Get device name set above in construct
$deviceNameDeviceB = $clientLightB->getDeviceName();
// or use device name set in shelly device
$deviceNameShelly = $clientLightB->getSettings(new \ShellyClient\Model\Request\SettingsRequest())->getName();
```

## Supported Platforms

* You need at least PHP 8.1

## Gen 2 and Gen 3 HTTP RPC

The existing `HTTP\Client` and its Gen 1 methods remain available. For devices
using the Gen 2+ RPC API, use `HTTP\RpcClient`:

```php
$plug = new \ShellyClient\HTTP\RpcClient('http://192.168.1.10');

// Switch component 0 on, then toggle it.
$previous = $plug->setSwitch(id: 0, on: true);
$plug->toggleSwitch(id: 0);

$status = $plug->getSwitchStatus(id: 0);
echo $status->isOn() ? 'On' : 'Off';
echo ' Power: ' . ($status->getPower() ?? 'not available') . ' W';
echo ' Total energy: ' . ($status->getTotalEnergy() ?? 'not available') . ' Wh';
```

`setSwitch` also accepts an optional `toggleAfter` timer in seconds.
`setSwitch` and `toggleSwitch` return the previous state via `wasOn()`;
use `getSwitchStatus` for the current state. Power, voltage, current and
energy may be unavailable depending on the device; their getters return
`null` in that case. `getTotalEnergy()` is in watt-hours.

The RPC client supports HTTP only. HTTP failures raise exceptions,
device RPC errors throw `ShellyClient\Exception\RpcException`, and invalid
responses throw `UnexpectedValueException`.

For devices with authentication enabled, inject a Guzzle client configured
for HTTP Digest authentication. This requires Guzzle's cURL handler and a
libcurl version supporting the device's SHA-256 Digest challenge:

```php
$http = new \GuzzleHttp\Client([
    'base_uri' => 'http://192.168.1.10',
    'timeout' => 5,
    'connect_timeout' => 5,
    'auth' => ['admin', 'your-device-password', 'digest'],
]);
$plug = new \ShellyClient\HTTP\RpcClient('http://192.168.1.10', $http);
```

When injecting a client, configure its `base_uri` and timeouts on that client.

The `ClientInterface` methods use Gen 2+ RPC methods:

| Method | RPC methods |
| --- | --- |
| `getStatus` | `Shelly.GetStatus` |
| `getSettings` | `Shelly.GetConfig`, `Shelly.GetStatus`, `Shelly.GetDeviceInfo`, optionally `Switch.SetConfig` |
| `getMeter` | `Shelly.GetStatus` (metered switch, light or PM1 component) |
| `getRelay` | `Switch.GetStatus`, optionally `Switch.Set` or `Switch.Toggle` |
| `getLight` | `Light.GetStatus`, optionally `Light.Set` or `Light.Toggle` |
| `getSettingsLight` | `Light.GetConfig`, `Light.GetStatus`, optionally `Light.SetConfig`, `Light.Set` or `Light.Toggle` |
| `getActions` | `Webhook.List` |

These methods map available RPC fields to the existing Gen 1 response models.
Fields with no equivalent or missing from a device are left uninitialized;
their legacy getters throw a PHP `Error` when accessed. Meter totals and
per-minute counters are converted to Gen 1 watt-minute units; totals are
rounded to the nearest watt-minute. The meter index is the component ID and
must identify exactly one metered switch, light or PM1 component.

Legacy settings writes other than `max_power`, webhook writes and filters, and
light color, effects and reset parameters are not supported and throw
`InvalidArgumentException`. A `max_power` write is supported only when the
device has exactly one switch with a `power_limit`.
Light auto-on/off delays, brightness and on/off/toggle commands are supported.
Relay timers require an on/off command; RPC cannot combine a timer with toggle.
Light toggle plus brightness requires two RPC commands, so it is not atomic.
The action response represents only the legacy input-on, switch-on and
switch-off events; multiple webhooks for one of those events cannot fit its
legacy shape and raise an exception. Other webhook events are not represented.
Device capabilities and RPC availability vary by model and firmware; see the
[Shelly RPC documentation](https://shelly-api-docs.shelly.cloud/gen2/ComponentsAndServices/Shelly/).

## Supported APIs
| API                | Code                          |
| -------------------|-------------------------------|
| /light             | $client->getLight();          |
| /meter             | $client->getMeter();          |
| /relay             | $client->getRelay();          |
| /settings          | $client->getSettings();       |
| /settings/actions  | $client->getActions();        |
| /settings/light    | $client->getSettingsLight();  |
| /status            | $client->getStatus();         |