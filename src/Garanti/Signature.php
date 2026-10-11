<?php

namespace CashierGaranti\Garanti;

use Carbon\CarbonImmutable;

/**
 * Garanti Kart Saklama / Switch hashes: UPPER(SHA256(fields joined . Switch password)).
 *
 * @see .reference/garanti-docs/clean/switch-satis-tokenli-3d-siz.md (JSON API)
 * @see .reference/garanti-docs/clean/switch-satis-3d-ile-odeme.md (3D form)
 * @see .reference/garanti-docs/clean/kart-saklama-kart-giris-ekrani-ile-token-alma.md (card entry page)
 */
class Signature
{
    public function __construct(protected string $switchId, protected string $password)
    {
    }

    public function switchId(): string
    {
        return $this->switchId;
    }

    /**
     * The "header" of every JSON request.
     */
    public function requestHeader(string $requestId, string $userId, string $timestamp): array
    {
        return [
            'requestId' => $requestId,
            'swtId' => $this->switchId,
            'userId' => $userId,
            'timestamp' => $timestamp,
            'hashedData' => $this->hash($requestId, $this->switchId, $userId, $timestamp),
        ];
    }

    /**
     * Verify a JSON response header.
     *
     * Verified in the test environment (2026-10-11): the response timestamp is ISO-8601
     * ("2026-10-10T23:50:54.023+00:00"), but the hash uses it as epoch milliseconds, as the
     * docs' "timestamp.getTime()" says.
     */
    public function verifyResponseHeader(array $header): bool
    {
        if (empty($header['hashedData'])) {
            return false;
        }

        $expected = $this->hash(
            (string) ($header['requestId'] ?? ''),
            (string) ($header['swtId'] ?? ''),
            (string) ($header['returnCode'] ?? ''),
            (string) ($header['reasonCode'] ?? ''),
            (string) ($header['message'] ?? ''),
            self::epochMillis($header['timestamp'] ?? ''),
        );

        return hash_equals($expected, strtoupper(trim((string) $header['hashedData'])));
    }

    /**
     * The 3D form hash (hashVersion 2.0).
     */
    public function threeDsRequest(array $form): string
    {
        return $this->hash(
            $form['swtId'], $form['orderId'] ?? '', $form['txnType'], $form['txnAmount'], $form['txnInstallmentCount'] ?? '',
            $form['successUrl'], $form['failureUrl'], $form['txnTimestamp'], $form['txnCurrencyCode'],
        );
    }

    /**
     * The hash on the 3D result form. It covers only the request id and the result codes,
     * not the amount, order or token: confirm the payment with an order inquiry.
     */
    public function verifyThreeDsCallback(array $fields): bool
    {
        if (empty($fields['hashedData'])) {
            return false;
        }

        $expected = $this->hash(
            (string) ($fields['requestId'] ?? ''),
            (string) ($fields['swtId'] ?? ''),
            (string) ($fields['returnCode'] ?? ''),
            (string) ($fields['reasonCode'] ?? ''),
            (string) ($fields['message'] ?? ''),
        );

        return hash_equals($expected, strtoupper(trim((string) $fields['hashedData'])));
    }

    /**
     * The hash on the card entry page result: token . requestId . success.
     */
    public function verifyCardPageCallback(array $fields): bool
    {
        if (empty($fields['hashedData'])) {
            return false;
        }

        $success = filter_var($fields['success'] ?? false, FILTER_VALIDATE_BOOL) ? 'true' : 'false';
        $expected = $this->hash((string) ($fields['token'] ?? ''), (string) ($fields['requestId'] ?? ''), $success);

        return hash_equals($expected, strtoupper(trim((string) $fields['hashedData'])));
    }

    public function hash(string ...$parts): string
    {
        return strtoupper(hash('sha256', implode('', $parts).$this->password));
    }

    /**
     * Response timestamps arrive as epoch milliseconds or ISO-8601; the hash uses milliseconds.
     */
    public static function epochMillis(mixed $timestamp): string
    {
        if (is_int($timestamp) || (is_string($timestamp) && ctype_digit($timestamp))) {
            return (string) $timestamp;
        }

        try {
            return (string) CarbonImmutable::parse((string) $timestamp)->getTimestampMs();
        } catch (\Throwable) {
            return (string) $timestamp;
        }
    }
}
