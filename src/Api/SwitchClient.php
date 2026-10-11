<?php

namespace CashierGaranti\Api;

use CashierCore\Events\GatewayCalled;
use CashierGaranti\Api\Responses\SwitchResponse;
use CashierGaranti\Exceptions\GarantiApiException;
use CashierGaranti\GarantiConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Garanti Kart Saklama / Switch JSON client.
 *
 * Every request carries a signed "header"; every response header is signed too.
 * Business errors come back as data (header.returnCode / reasonCode, errorMap);
 * only transport failures throw GarantiApiException.
 */
class SwitchClient
{
    /** Request fields that must never be logged. */
    protected const SENSITIVE = ['card.number', 'card.cvv', 'header.hashedData'];

    public function __construct(
        protected HttpFactory $http,
        protected Signature $signature,
        protected GarantiConfig $config,
    ) {
    }

    /**
     * @template T of SwitchResponse
     *
     * @param  string|null  $requestId  unique per request (Garanti rejects a reused one); random when null
     * @param  class-string<T>  $as
     * @return T
     *
     * @throws GarantiApiException on connection errors, 5xx and non-JSON responses
     */
    public function post(string $path, array $body, ?string $requestId = null, string $as = SwitchResponse::class): SwitchResponse
    {
        $path = '/'.ltrim($path, '/');
        $requestId ??= bin2hex(random_bytes(16));
        $body = ['header' => $this->signature->requestHeader($requestId, $this->config->userId, (string) now()->getTimestampMs())] + $body;
        $started = microtime(true);

        try {
            $response = $this->http
                ->acceptJson()
                ->asJson()
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->post($this->config->baseUrl.$path, $body);
        } catch (ConnectionException $e) {
            $this->report($path, $body, null, null, $started, $e->getMessage());

            throw GarantiApiException::connectionFailed($path, $e);
        }

        $data = $response->json();
        $this->report($path, $body, is_array($data) ? $data : mb_substr($response->body(), 0, 1000), $response->status(), $started);

        if ($response->serverError() || ! is_array($data)) {
            throw GarantiApiException::invalidResponse($path, $response->status(), $response->body());
        }

        $header = is_array($data['header'] ?? null) ? $data['header'] : [];
        $verified = $this->signature->verifyResponseHeader($header) && ($header['requestId'] ?? null) === $requestId;

        return new $as($data, $verified, $requestId);
    }

    public function baseUrl(): string
    {
        return $this->config->baseUrl;
    }

    public function userId(): string
    {
        return $this->config->userId;
    }

    protected function report(string $path, array $body, array|string|null $response, ?int $status, float $started, ?string $error = null): void
    {
        foreach (self::SENSITIVE as $field) {
            if (data_get($body, $field) !== null) {
                data_set($body, $field, '***');
            }
        }

        GatewayCalled::dispatch($this->config->gateway, 'POST', $path, $body, $response, $status, (microtime(true) - $started) * 1000, $error);
    }
}
