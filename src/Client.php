<?php

namespace Nightround\Monitoring;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Nightround\Monitoring\Exceptions\ApiException;
use Nightround\Monitoring\Exceptions\ValidationException;

/**
 * $monitoring = Client::withToken('TEAM-API-TOKEN');   // or new Client('https://your-own-host', 'TEAM-API-TOKEN')
 * $monitor = $monitoring->createMonitor(['url' => 'https://example.com']);
 *
 * Every method throws ApiException when the API cannot be reached or refuses, and its
 * subclass ValidationException when the data was wrong.
 */
class Client
{
    /** The hosted service. */
    public const URL = 'https://www.nightround.app';

    private ClientInterface $http;

    private string $api;

    /**
     * @param  ClientInterface|null  $http  your own Guzzle client, e.g. for a proxy or another timeout
     */
    public function __construct(string $baseUrl, private readonly string $token, ?ClientInterface $http = null)
    {
        $this->api = rtrim($baseUrl, '/').'/api/v1/';
        $this->http = $http ?? new Guzzle(['timeout' => 30]);
    }

    /**
     * A client of the hosted service at Client::URL: all it needs is your team's API token.
     */
    public static function withToken(string $token, ?ClientInterface $http = null): self
    {
        return new self(self::URL, $token, $http);
    }

    /** @return list<array<string, mixed>> */
    public function monitors(): array
    {
        $monitors = [];
        $page = 1;

        do {
            $response = $this->request('GET', 'monitors', ['query' => ['page' => $page]]);
            $monitors = array_merge($monitors, $response['data'] ?? throw $this->unexpected());
            $page++;
        } while (($response['meta']['current_page'] ?? 1) < ($response['meta']['last_page'] ?? 1));

        return $monitors;
    }

    /** @return array<string, mixed> */
    public function monitor(int $id): array
    {
        return $this->data('GET', "monitors/{$id}");
    }

    /**
     * @param  array<string, mixed>  $attributes  url (required), name, method, check_interval_minutes…
     * @return array<string, mixed>
     */
    public function createMonitor(array $attributes): array
    {
        return $this->data('POST', 'monitors', ['json' => $attributes]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function updateMonitor(int $id, array $attributes): array
    {
        return $this->data('PATCH', "monitors/{$id}", ['json' => $attributes]);
    }

    public function deleteMonitor(int $id): void
    {
        $this->request('DELETE', "monitors/{$id}");
    }

    /**
     * Uptime checks, newest first: the last 100 unless asked otherwise.
     *
     * @param  array<string, scalar>  $query  page, per_page (up to 500), from, to (a day or an ISO 8601 time, UTC), result (up|failed), purpose, location
     * @return list<array<string, mixed>>
     */
    public function results(int $monitorId, array $query = []): array
    {
        return $this->data('GET', "monitors/{$monitorId}/results", ['query' => $query]);
    }

    /**
     * Outages, newest first: the last 100 unless asked otherwise.
     *
     * @param  array<string, scalar>  $query  page, per_page, from, to
     * @return list<array<string, mixed>>
     */
    public function incidents(int $monitorId, array $query = []): array
    {
        return $this->data('GET', "monitors/{$monitorId}/incidents", ['query' => $query]);
    }

    /**
     * What the scheduled checks (certificate, domain, DNS, hosting…) found, newest first.
     *
     * @param  array<string, scalar>  $query  page, per_page, from, to, check (a check type such as certificate), status
     * @return list<array<string, mixed>>
     */
    public function checkRuns(int $monitorId, array $query = []): array
    {
        return $this->data('GET', "monitors/{$monitorId}/check-runs", ['query' => $query]);
    }

    /**
     * Holds alerts back, e.g. around a deploy. Returns the period with its id for endMaintenance().
     *
     * @return array<string, mixed>
     */
    public function startMaintenance(int $monitorId, int $minutes, ?string $reason = null): array
    {
        return $this->data('POST', "monitors/{$monitorId}/maintenance", ['json' => array_filter(['minutes' => $minutes, 'reason' => $reason])]);
    }

    public function endMaintenance(int $monitorId, int $periodId): void
    {
        $this->request('DELETE', "monitors/{$monitorId}/maintenance/{$periodId}");
    }

    /**
     * Silences a monitor's problem alerts for a while.
     *
     * @param  string|null  $subject  uptime, performance, scheduled_task or a check type such as certificate; null for every alert
     * @return array<string, mixed> id, subject and until
     */
    public function snooze(int $monitorId, int $minutes, ?string $subject = null): array
    {
        return $this->data('POST', "monitors/{$monitorId}/snooze", ['json' => ['minutes' => $minutes] + ($subject === null ? [] : ['subject' => $subject])]);
    }

    /** Ends the monitor's snoozes: all of them, or only the one for $subject. */
    public function wake(int $monitorId, ?string $subject = null): void
    {
        $this->request('DELETE', "monitors/{$monitorId}/snooze", $subject === null ? [] : ['query' => ['subject' => $subject]]);
    }

    /** @return list<array<string, mixed>> */
    public function scheduledTasks(int $monitorId): array
    {
        return $this->data('GET', "monitors/{$monitorId}/scheduled-tasks");
    }

    /**
     * Replaces the monitor's list: tasks not sent are removed.
     *
     * @param  list<array{name: string, cron_expression: string, grace_minutes?: int}>  $tasks
     * @return list<array<string, mixed>>
     */
    public function syncScheduledTasks(int $monitorId, array $tasks): array
    {
        return $this->data('PUT', "monitors/{$monitorId}/scheduled-tasks", ['json' => ['tasks' => $tasks]]);
    }

    /**
     * Resellers only: the client teams.
     *
     * @return list<array<string, mixed>>
     */
    public function clientTeams(): array
    {
        return $this->data('GET', 'reseller/teams');
    }

    /**
     * Resellers only. The new team's own token is in the answer and is not shown again.
     *
     * @return array<string, mixed> id, name and token
     */
    public function createClientTeam(string $name): array
    {
        return $this->data('POST', 'reseller/teams', ['json' => ['name' => $name]]);
    }

    /** Resellers only: another token for a client team. */
    public function createClientToken(int $teamId): string
    {
        return (string) ($this->data('POST', "reseller/teams/{$teamId}/tokens")['token'] ?? throw $this->unexpected());
    }

    /** Resellers only: deletes the client team and everything in it. */
    public function deleteClientTeam(int $teamId): void
    {
        $this->request('DELETE', "reseller/teams/{$teamId}");
    }

    /**
     * The "data" of an answer.
     *
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private function data(string $method, string $uri, array $options = []): array
    {
        $data = $this->request($method, $uri, $options)['data'] ?? null;

        return is_array($data) ? $data : throw $this->unexpected();
    }

    private function unexpected(int $status = 200): ApiException
    {
        return new ApiException("That answer did not come from the monitoring API: check the base URL ({$this->api}).", $status);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, array $options = []): array
    {
        $options['headers'] = [
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json',
            'User-Agent' => 'nightround/monitoring-php',
        ];
        // A redirected POST would arrive as a GET, and the token could go to another host.
        $options['allow_redirects'] = false;

        try {
            $response = $this->http->request($method, $this->api.$uri, $options);
        } catch (GuzzleException $exception) {
            $response = $exception instanceof RequestException ? $exception->getResponse() : null;

            if ($response === null) {
                throw new ApiException($exception->getMessage(), 0, previous: $exception);
            }
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);

        if ($status >= 300 && $status < 400) {
            throw new ApiException("The API redirected to {$response->getHeaderLine('Location')}: check the base URL ({$this->api}).", $status);
        }

        if ($status === 422) {
            $body = is_array($body) ? $body : [];

            throw new ValidationException((string) ($body['message'] ?? 'The data was invalid.'), $status, $body);
        }

        if ($status >= 400) {
            $body = is_array($body) ? $body : [];

            throw new ApiException((string) ($body['message'] ?? "The API answered {$status}."), $status, $body);
        }

        if ($status === 204) {
            return [];
        }

        return is_array($body) ? $body : throw $this->unexpected($status);
    }
}
