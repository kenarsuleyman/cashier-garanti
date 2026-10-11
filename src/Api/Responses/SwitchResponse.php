<?php

namespace CashierGaranti\Api\Responses;

/**
 * A Kart Saklama / Switch JSON response: a signed "header" with returnCode / reasonCode,
 * an optional "errorMap" (validation errors) and endpoint-specific data.
 */
class SwitchResponse
{
    /** Switch return codes for a malformed request (a bug, not a decline). */
    protected const REJECTED_REQUEST_CODES = ['10', '11', '83'];

    final public function __construct(
        protected array $data,
        /** The response header hash matched and echoed our request id. */
        public readonly bool $verified,
        /** The requestId we sent. */
        public readonly string $requestId,
    ) {
    }

    public function returnCode(): string
    {
        return (string) ($this->data['header']['returnCode'] ?? '');
    }

    public function reasonCode(): string
    {
        return (string) ($this->data['header']['reasonCode'] ?? '');
    }

    /** "returnCode/reasonCode", e.g. "12/1202". */
    public function code(): string
    {
        return trim($this->returnCode()).'/'.trim($this->reasonCode());
    }

    public function message(): ?string
    {
        return $this->data['header']['message'] ?? null;
    }

    public function ok(): bool
    {
        return $this->returnCode() === '00';
    }

    public function is(string $returnCode, ?string $reasonCode = null): bool
    {
        return $this->returnCode() === $returnCode && ($reasonCode === null || $this->reasonCode() === $reasonCode);
    }

    /**
     * @return array<string, string> field => problem
     */
    public function errorMap(): array
    {
        return is_array($this->data['errorMap'] ?? null) ? $this->data['errorMap'] : [];
    }

    /**
     * Verified in the test environment: a reused requestId is a validation error
     * (11/1100, errorMap['header.requestId'] "RequestId daha önce kullanılmış").
     */
    public function reusedRequestId(): bool
    {
        return isset($this->errorMap()['header.requestId']);
    }

    /** The request itself was rejected (validation, format): a bug, not a decline. */
    public function rejected(): bool
    {
        return in_array($this->returnCode(), self::REJECTED_REQUEST_CODES, true);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    /** The decoded body, as stored on payments ("raw"). */
    public function toArray(): array
    {
        return $this->data;
    }

    /** The error message including the errorMap, for exceptions. */
    public function errorSummary(): string
    {
        $message = (string) ($this->message() ?? 'Garanti rejected the request.');

        if ($map = $this->errorMap()) {
            $message .= ': '.collect($map)->map(fn ($error, $field) => "{$field} {$error}")->implode('; ');
        }

        return $message;
    }

    public static function from(SwitchResponse $response): static
    {
        return new static($response->data, $response->verified, $response->requestId);
    }
}
