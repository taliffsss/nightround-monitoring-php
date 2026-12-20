<?php

namespace Nightround\Monitoring\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Nightround\Monitoring\Client;
use Nightround\Monitoring\Exceptions\ApiException;
use Nightround\Monitoring\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    /** A client whose answers are the given ones, in order. No base URL or headers of its own. */
    private function client(Response|\Throwable ...$answers): Client
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(Middleware::history($this->sent));

        return new Client('https://monitoring.test/', 'secret-token', new Guzzle(['handler' => $stack]));
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private function sentLine(int $index): string
    {
        $request = $this->sent[$index]['request'];

        return trim($request->getMethod().' '.$request->getUri().' '.$request->getBody());
    }

    public function test_it_sends_the_token_to_the_api_even_with_an_http_client_of_your_own(): void
    {
        $this->client(self::json(['data' => ['id' => 7]]))->monitor(7);

        $this->assertSame('GET https://monitoring.test/api/v1/monitors/7', $this->sentLine(0));
        $this->assertSame('Bearer secret-token', $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $this->sent[0]['request']->getHeaderLine('Accept'));
    }

    public function test_it_talks_to_nightround_app_when_given_only_a_token(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::json(['data' => ['id' => 7]])]));
        $stack->push(Middleware::history($this->sent));

        Client::withToken('secret-token', new Guzzle(['handler' => $stack]))->monitor(7);

        $this->assertSame('GET https://www.nightround.app/api/v1/monitors/7', $this->sentLine(0));
        $this->assertSame('Bearer secret-token', $this->sent[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_it_reads_every_page_of_monitors(): void
    {
        $client = $this->client(
            self::json(['data' => [['id' => 7]], 'meta' => ['current_page' => 1, 'last_page' => 2]]),
            self::json(['data' => [['id' => 8]], 'meta' => ['current_page' => 2, 'last_page' => 2]]),
        );

        $this->assertSame([7, 8], array_column($client->monitors(), 'id'));
    }

    public function test_it_reports_what_was_wrong_with_the_data(): void
    {
        try {
            $this->client(self::json(['message' => 'The url field is required.', 'errors' => ['url' => ['The url field is required.']]], 422))->createMonitor([]);
            $this->fail('No validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertArrayHasKey('url', $exception->errors());
        }
    }

    public function test_it_turns_a_server_that_cannot_be_reached_into_an_api_exception(): void
    {
        $client = $this->client(new ConnectException('Could not resolve host', new Request('GET', 'monitors')));

        try {
            $client->monitors();
            $this->fail('No exception.');
        } catch (ApiException $exception) {
            $this->assertSame(0, $exception->status);
            $this->assertInstanceOf(ConnectException::class, $exception->getPrevious());
        }
    }

    public function test_it_never_follows_a_redirect_with_your_token(): void
    {
        $client = $this->client(new Response(301, ['Location' => 'https://elsewhere.test/api/v1/monitors']), self::json(['data' => []]));

        try {
            $client->createMonitor(['url' => 'https://example.com']);
            $this->fail('No exception.');
        } catch (ApiException $exception) {
            $this->assertSame(301, $exception->status);
            $this->assertStringContainsString('https://elsewhere.test', $exception->getMessage());
        }

        $this->assertCount(1, $this->sent);
    }

    public function test_it_rejects_an_answer_that_is_not_from_the_api(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('base URL');

        $this->client(new Response(200, ['Content-Type' => 'text/html'], '<!DOCTYPE html><title>Sign in</title>'))->monitor(7);
    }

    public function test_it_snoozes_and_wakes_alerts(): void
    {
        $client = $this->client(
            self::json(['data' => ['id' => 3, 'subject' => null, 'until' => '2026-12-20T12:00:00+00:00']], 201),
            self::json(['data' => ['id' => 4, 'subject' => 'uptime', 'until' => '2026-12-20T12:00:00+00:00']], 201),
            new Response(204),
            new Response(204),
        );

        $this->assertSame(3, $client->snooze(7, 120)['id']);
        $this->assertSame(4, $client->snooze(7, 120, 'uptime')['id']);
        $client->wake(7);
        $client->wake(7, 'uptime');

        $this->assertSame('POST https://monitoring.test/api/v1/monitors/7/snooze {"minutes":120}', $this->sentLine(0));
        $this->assertSame('POST https://monitoring.test/api/v1/monitors/7/snooze {"minutes":120,"subject":"uptime"}', $this->sentLine(1));
        $this->assertSame('DELETE https://monitoring.test/api/v1/monitors/7/snooze', $this->sentLine(2));
        $this->assertSame('DELETE https://monitoring.test/api/v1/monitors/7/snooze?subject=uptime', $this->sentLine(3));
    }

    public function test_it_manages_a_resellers_client_teams(): void
    {
        $client = $this->client(
            self::json(['data' => [['id' => 5, 'name' => 'Client Ltd', 'monitors' => 0]]]),
            self::json(['data' => ['id' => 6, 'name' => 'Other Ltd', 'token' => '1|abc']], 201),
            self::json(['data' => ['token' => '2|def']], 201),
            new Response(204),
        );

        $this->assertSame('Client Ltd', $client->clientTeams()[0]['name']);
        $this->assertSame('1|abc', $client->createClientTeam('Other Ltd')['token']);
        $this->assertSame('2|def', $client->createClientToken(6));
        $client->deleteClientTeam(6);

        $this->assertSame('GET https://monitoring.test/api/v1/reseller/teams', $this->sentLine(0));
        $this->assertSame('POST https://monitoring.test/api/v1/reseller/teams {"name":"Other Ltd"}', $this->sentLine(1));
        $this->assertSame('POST https://monitoring.test/api/v1/reseller/teams/6/tokens', $this->sentLine(2));
        $this->assertSame('DELETE https://monitoring.test/api/v1/reseller/teams/6', $this->sentLine(3));
    }

    public function test_it_holds_alerts_during_a_deploy(): void
    {
        $client = $this->client(self::json(['data' => ['id' => 3]], 201), new Response(204));

        $client->endMaintenance(7, $client->startMaintenance(7, 15, 'Deploy')['id']);

        $this->assertSame('POST https://monitoring.test/api/v1/monitors/7/maintenance {"minutes":15,"reason":"Deploy"}', $this->sentLine(0));
        $this->assertSame('DELETE https://monitoring.test/api/v1/monitors/7/maintenance/3', $this->sentLine(1));
    }
}
