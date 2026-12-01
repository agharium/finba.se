<?php

namespace App\Support\Geo;

use App\Support\Geo\Exceptions\GeoAuthenticationException;
use App\Support\Geo\Exceptions\GeoConnectionException;
use App\Support\Geo\Exceptions\GeoException;
use App\Support\Geo\Exceptions\GeoNotFoundException;
use App\Support\Geo\Exceptions\GeoRateLimitException;
use App\Support\Geo\Exceptions\GeoResponseException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class GeoClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeout,
        private readonly int $connectTimeout,
        private readonly int $retryAttempts,
        private readonly int $retryDelay,
        private readonly string $userAgent,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|list<mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $endpoint = '/'.ltrim($path, '/');

        try {
            $response = $this->request()
                ->get($endpoint, $query);

            if (! $response->successful()) {
                throw $this->mapFailedResponse($response, $endpoint);
            }

            $payload = $response->json();

            if (! is_array($payload)) {
                throw new GeoResponseException(
                    'Geo service returned a non-JSON object/array payload.',
                    $response->status(),
                    $endpoint,
                );
            }

            return $payload;
        } catch (GeoException $exception) {
            throw $exception;
        } catch (ConnectionException) {
            throw new GeoConnectionException(
                'Geo service connection failed.',
                $endpoint,
            );
        } catch (RequestException $exception) {
            throw $this->mapFailedResponse($exception->response, $endpoint);
        } catch (Throwable) {
            throw new GeoException(
                'Geo service unexpected error.',
                endpoint: $endpoint,
            );
        }
    }

    private function request(): PendingRequest
    {
        $headers = [
            'User-Agent' => $this->userAgent,
        ];

        if (filled($this->apiKey)) {
            $headers['X-API-Key'] = $this->apiKey;
        }

        $request = Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withHeaders($headers)
            ->withoutRedirecting();

        if ($this->retryAttempts > 0) {
            $request = $request->retry(
                $this->retryAttempts,
                $this->retryDelay,
                function (?Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    return $exception instanceof RequestException
                        && $exception->response->serverError();
                },
                throw: false,
            );
        }

        return $request;
    }

    private function mapFailedResponse(Response $response, string $endpoint): GeoException
    {
        $status = $response->status();
        $message = "Geo service request failed with HTTP {$status}.";

        return match (true) {
            $status === 401 => new GeoAuthenticationException($message, $endpoint),
            $status === 404 => new GeoNotFoundException($message, $endpoint),
            $status === 429 => new GeoRateLimitException(
                $message,
                $this->retryAfterSeconds($response),
                $endpoint,
            ),
            default => new GeoException($message, $status, $endpoint),
        };
    }

    private function retryAfterSeconds(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        if (is_numeric($header)) {
            return max(1, (int) $header);
        }

        $payload = $response->json();

        if (is_array($payload)
            && isset($payload['error'])
            && is_array($payload['error'])
            && isset($payload['error']['retryAfter'])
            && is_numeric($payload['error']['retryAfter'])) {
            return max(1, (int) $payload['error']['retryAfter']);
        }

        return null;
    }
}
