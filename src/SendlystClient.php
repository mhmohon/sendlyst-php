<?php

namespace Sendlyst;

use Sendlyst\Exceptions\AuthenticationException;
use Sendlyst\Exceptions\AuthorizationException;
use Sendlyst\Exceptions\SendlystException;
use Sendlyst\Exceptions\NotFoundException;
use Sendlyst\Exceptions\RateLimitException;
use Sendlyst\Exceptions\ServerException;
use Sendlyst\Exceptions\ValidationException;
use Sendlyst\Http\CurlTransport;
use Sendlyst\Http\Response;
use Sendlyst\Http\RetryingTransport;
use Sendlyst\Http\Transport;
use Sendlyst\Resources\Contacts;
use Sendlyst\Resources\Objects;
use Sendlyst\Resources\Plans;
use Sendlyst\Resources\Payments;
use Sendlyst\Resources\Subscriptions;
use Sendlyst\Resources\Events;

/**
 * Entry point:
 *
 *     $sendlyst = new SendlystClient(new Config(apiKey: 'eh_live_...', baseUrl: 'https://host/api/v1'));
 *     $sendlyst->events()->track('signup_completed', externalId: 'user-1', properties: ['plan' => 'pro']);
 *     $sendlyst->contacts()->upsert(['external_id' => 'user-1', 'email' => 'jane@example.com']);
 *
 * The wire contract is apps/sendlyst/docs/data-sync/06-rest-api-and-webhooks.md.
 *
 * Pass any Transport (e.g. Psr18Transport) to route HTTP through your own
 * stack; retries wrap whatever transport is used.
 */
class SendlystClient
{
    public const VERSION = '0.5.0';

    private readonly Transport $transport;

    private ?Events $events = null;

    private ?Contacts $contacts = null;

    public function __construct(
        private readonly Config $config,
        ?Transport $transport = null,
        ?callable $retrySleeper = null,
    ) {
        $this->transport = new RetryingTransport(
            $transport ?? new CurlTransport($config->timeout),
            $config->maxRetries,
            $config->retryBaseMs,
            $retrySleeper,
        );
    }

    public function events(): Events
    {
        return $this->events ??= new Events($this);
    }

    public function contacts(): Contacts
    {
        return $this->contacts ??= new Contacts($this);
    }

    public function plans(): Plans
    {
        return new Plans($this);
    }

    public function subscriptions(): Subscriptions
    {
        return new Subscriptions($this);
    }

    public function payments(): Payments
    {
        return new Payments($this);
    }

    /** Objects of one type, e.g. objects('book'). */
    public function objects(string $type): Objects
    {
        return new Objects($this, $type);
    }

    /**
     * Verify the credential and see its group, connection and scopes,
     * without writing any data.
     *
     * @return array<string, mixed>
     */
    public function ping(): array
    {
        return $this->request('GET', '/ping');
    }

    /**
     * GET /connection — check in and receive any command left for this app in
     * Sendlyst (e.g. "Sync existing data": ['type' => 'backfill', 'id' => ...]).
     *
     * @return array{connection?: array<string, mixed>, pending_command?: array<string, mixed>|null}
     */
    public function connection(): array
    {
        return $this->request('GET', '/connection');
    }

    /**
     * POST /connection/sync-runs — report a command's progress so Sendlyst can
     * show it: status running, then done or failed, with counts.
     *
     * @param  array{command_id: string, status: string, created?: int, updated?: int, rejected?: int, message?: string|null}  $report
     * @return array<string, mixed>
     */
    public function reportSync(array $report): array
    {
        return $this->request('POST', '/connection/sync-runs', $report);
    }

    /**
     * PUT /connection/schema — declare what the app's data means, so Sendlyst
     * can show it without guessing. Meters: a contact attribute that counts
     * usage, optionally out of another holding each person's allowance.
     * Replaces what this connection declared before; ['meters' => []] clears it.
     *
     * @param  array{meters: list<array{used: string, limit?: string|null, label?: string|null}>}  $schema
     * @return array<string, mixed>
     */
    public function describe(array $schema): array
    {
        return $this->request('PUT', '/connection/schema', $schema);
    }

    /**
     * Perform an API call and return the decoded JSON body. 2xx/202 only —
     * every error status maps to a typed exception.
     *
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $json = null): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->config->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->config->userAgent,
        ];

        if ($this->config->commandUrl !== null && $this->config->commandUrl !== '') {
            $headers['EngageHub-Command-Url'] = $this->config->commandUrl;
        }

        $body = null;
        $url = $this->config->baseUrl.$path;

        if ($json !== null) {
            if ($this->config->group !== null) {
                $json['group'] ??= $this->config->group;
            }

            $headers['Content-Type'] = 'application/json';
            $body = json_encode($json, JSON_THROW_ON_ERROR);
        } elseif ($this->config->group !== null) {
            $url .= (str_contains($path, '?') ? '&' : '?').'group='.rawurlencode($this->config->group);
        }

        $response = $this->transport->send($method, $url, $headers, $body);

        if ($response->status >= 400) {
            $this->throwFor($response);
        }

        return $response->json();
    }

    private function throwFor(Response $response): never
    {
        $data = $response->json();
        $message = is_string($data['message'] ?? null) && $data['message'] !== ''
            ? $data['message']
            : "Sendlyst API responded with HTTP {$response->status}.";

        throw match (true) {
            $response->status === 401 => new AuthenticationException($message),
            $response->status === 403 => new AuthorizationException($message),
            $response->status === 404 => new NotFoundException($message),
            $response->status === 422 => new ValidationException($message, (array) ($data['errors'] ?? [])),
            $response->status === 429 => new RateLimitException(
                $message,
                is_numeric($retryAfter = $response->header('Retry-After')) ? (int) $retryAfter : null,
            ),
            $response->status >= 500 => new ServerException($message),
            default => new SendlystException($message),
        };
    }
}
