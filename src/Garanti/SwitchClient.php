<?php

namespace CashierGaranti\Garanti;

use CashierGaranti\Exceptions\GarantiApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;

/**
 * Garanti Kart Saklama / Switch JSON client.
 *
 * Every request carries a signed "header"; every response header is signed too.
 * Business errors come back as data (header.returnCode / reasonCode, errorMap);
 * only transport failures throw GarantiApiException.
 */
class SwitchClient
{
    public function __construct(
        protected HttpFactory $http,
        protected Signature $signature,
        protected string $baseUrl,
        protected string $userId,
        protected array $options = [],
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param  string|null  $requestId  unique per request (Garanti rejects a reused one); random when null
     * @return array<string, mixed> the decoded body plus "_verified" (response header hash valid)
     */
    public function post(string $path, array $body, ?string $requestId = null): array
    {
        $path = '/'.ltrim($path, '/');
        $requestId ??= bin2hex(random_bytes(16));

        $body = ['header' => $this->signature->requestHeader($requestId, $this->userId, (string) now()->getTimestampMs())] + $body;

        try {
            $response = $this->http
                ->acceptJson()
                ->asJson()
                ->timeout((int) ($this->options['timeout'] ?? 45))
                ->connectTimeout((int) ($this->options['connect_timeout'] ?? 10))
                ->post($this->baseUrl.$path, $body);
        } catch (ConnectionException $e) {
            throw GarantiApiException::connectionFailed($path, $e);
        }

        $data = $response->json();

        if ($response->serverError() || ! is_array($data)) {
            $this->log($path, ['http_status' => $response->status(), 'body' => mb_substr($response->body(), 0, 1000)]);

            throw GarantiApiException::invalidResponse($path, $response->status(), $response->body());
        }

        $header = is_array($data['header'] ?? null) ? $data['header'] : [];

        if (($header['returnCode'] ?? null) !== '00') {
            $this->log($path, array_intersect_key($header, array_flip(['returnCode', 'reasonCode', 'message'])) + ['errorMap' => $data['errorMap'] ?? null]);
        }

        $data['_verified'] = $this->signature->verifyResponseHeader($header) && ($header['requestId'] ?? null) === $requestId;
        $data['_requestId'] = $requestId;

        return $data;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    protected function log(string $path, array $context): void
    {
        if (! empty($this->options['logger'])) {
            Log::channel($this->options['logger'])->warning("Garanti request failed: POST {$path}", $context);
        }
    }
}
