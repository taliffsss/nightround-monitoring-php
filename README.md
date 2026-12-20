# nightround/monitoring-php

PHP client for the Nightround website monitoring API: monitors, check history, outages, maintenance, snoozes, scheduled tasks and reseller teams.

## Requirements

PHP 8.2 or later. Uses Guzzle 7.

## Install

```bash
composer require nightround/monitoring-php
```

## Quick start

Create a team API token under **Team → API tokens**. Give it "Can make changes" if you will create or edit anything.

```php
use Nightround\Monitoring\Client;

$monitoring = Client::withToken(getenv('MONITORING_TOKEN'));   // https://www.nightround.app
// running your own installation: new Client('https://your-host', getenv('MONITORING_TOKEN'))

$monitor = $monitoring->createMonitor(['url' => 'https://example.com', 'check_interval_minutes' => 5]);

// hold alerts during a deploy
$period = $monitoring->startMaintenance($monitor['id'], minutes: 15, reason: 'Deploy');
// … deploy …
$monitoring->endMaintenance($monitor['id'], $period['id']);
```

## Methods

| Method | Does |
|---|---|
| `monitors()`, `monitor($id)` | List every monitor, or read one with its checks |
| `createMonitor($attributes)`, `updateMonitor($id, $attributes)`, `deleteMonitor($id)` | Change monitors; the attributes are the API's fields |
| `results($monitorId, $query)` | Uptime checks, newest first: the last 100, or as `page`, `per_page`, `from`, `to` and `result` ask |
| `incidents($monitorId, $query)` | Outages, newest first |
| `checkRuns($monitorId, $query)` | What the scheduled checks found; filter with `check` and `status` |
| `startMaintenance($monitorId, $minutes, $reason)`, `endMaintenance($monitorId, $periodId)` | Hold alerts for a while |
| `snooze($monitorId, $minutes, $subject)`, `wake($monitorId, $subject)` | Silence one kind of alert, or all of them |
| `scheduledTasks($monitorId)`, `syncScheduledTasks($monitorId, $tasks)` | Read or replace a monitor's scheduled tasks |
| `clientTeams()`, `createClientTeam($name)`, `createClientToken($teamId)`, `deleteClientTeam($teamId)` | Resellers: one team per client |

```php
$failed = $monitoring->results($monitor['id'], ['from' => '2026-12-01', 'result' => 'failed']);

$monitoring->snooze($monitor['id'], 120, 'certificate');
$monitoring->wake($monitor['id']);
```

## Errors

Every method throws `Nightround\Monitoring\Exceptions\ApiException` when the API cannot be reached (`status` 0) or refuses (`status` is the HTTP status, `body` the answer). Wrong data throws its subclass `ValidationException`, with `errors()` by field.

```php
use Nightround\Monitoring\Exceptions\ApiException;
use Nightround\Monitoring\Exceptions\ValidationException;

try {
    $monitoring->createMonitor(['url' => 'nonsense']);
} catch (ValidationException $e) {
    print_r($e->errors());
} catch (ApiException $e) {
    error_log("Monitoring: {$e->status} {$e->getMessage()}");
}
```

The client never follows redirects, so that your token is not sent elsewhere. Use the exact address of your installation, with `https://`.

## Your own HTTP client

Pass any Guzzle client as the third argument, for a proxy or another timeout. The token and the address still come from the first two.

```php
$monitoring = new Client($url, $token, new GuzzleHttp\Client(['timeout' => 10, 'proxy' => 'http://proxy:3128']));
```

## Laravel

To have your scheduled tasks watched without writing any code, use [nightround/monitoring-laravel](https://github.com/taliffsss/nightround-monitoring-laravel).

## Licence

MIT
