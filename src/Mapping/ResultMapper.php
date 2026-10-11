<?php

namespace CashierGaranti\Mapping;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\Money;
use CashierGaranti\Api\Responses\OrderInquiryResponse;
use CashierGaranti\Api\Responses\PaymentResponse;
use CashierGaranti\Api\Responses\SwitchResponse;
use CashierGaranti\Support\CardFormat;

/**
 * Garanti responses => cashier-core ChargeResults.
 */
final class ResultMapper
{
    /** Bank (ISO 8583) response codes after which the same card should not be retried. */
    public const HARD_BANK_CODES = ['03', '04', '07', '12', '14', '15', '33', '36', '38', '41', '43', '54', '57', '62'];

    /** Kart Saklama errors meaning the token cannot be used any more. */
    public const DEAD_TOKEN_REASONS = ['8400', '500', '401', '402'];

    /**
     * A token/card payment response.
     *
     * @throws InvalidGatewayRequest when the request itself was rejected (validation errors)
     */
    public function payment(string $key, Money $amount, PaymentResponse $response): ChargeResult
    {
        if ($response->approved()) {
            // A success we cannot verify: reconcile it with the order inquiry.
            return $response->verified
                ? ChargeResult::succeeded($key, $response->requestId, $amount, null, $response->toArray())
                : ChargeResult::unknown($key, 'Response signature mismatch.', $response->toArray());
        }

        if ($response->declined()) {
            return $response->needs3ds()
                ? ChargeResult::requiresAction($key, $response->bankCode(), $response->bankMessage(), $response->toArray())
                : ChargeResult::failed($key, $response->bankCode(), $response->bankMessage(), $this->declineType($response->bankCode()), raw: $response->toArray());
        }

        // Kart Saklama errors happen before the bank is contacted.
        if ($response->tokenError()) {
            return ChargeResult::failed($key, $response->code(), $response->message() ?? 'The saved card cannot be used.',
                in_array($response->reasonCode(), self::DEAD_TOKEN_REASONS, true) ? DeclineType::Hard : DeclineType::Soft, raw: $response->toArray());
        }

        // Verified: a reused requestId is a validation error. The first attempt with this key exists.
        if ($response->reusedRequestId()) {
            return ChargeResult::unknown($key, 'The request id was already used.', $response->toArray());
        }

        if ($response->rejected()) {
            throw $this->invalidRequest($response);
        }

        // 12/1200 (the order already has a sale), 03 (POS unreachable), 31 (POS response not
        // processed), 67, 99 and anything unexpected: the outcome is unknown, reconcile it.
        return ChargeResult::unknown($key, $response->message() ?? 'Unknown outcome.', $response->toArray());
    }

    /**
     * An order inquiry; null when Garanti has no such order.
     */
    public function inquiry(string $orderId, OrderInquiryResponse $response, ?Money $expected = null): ?ChargeResult
    {
        if ($response->notFound()) {
            return null;
        }

        if ($response->pending3ds()) {
            return ChargeResult::unknown($orderId, 'The 3D Secure payment is not complete yet.', $response->toArray());
        }

        if ($response->rejected()) {
            throw $this->invalidRequest($response);
        }

        if (! $response->hasOrder()) {
            return ChargeResult::unknown($orderId, $response->message() ?? 'Order inquiry failed.', $response->toArray());
        }

        if (! $response->verified) {
            return ChargeResult::unknown($orderId, 'Order inquiry signature mismatch.', $response->toArray());
        }

        return match ($response->statusCode()) {
            // A sale went through (later refunds and voids do not change that).
            '00' => ChargeResult::succeeded(
                $orderId,
                // For refunds: the sale's own request id (e.g. "RQST…" for payment page sales).
                $response->saleRequestId() ?? $orderId,
                Money::fromDecimal($response->originalAmount() ?? $expected?->toDecimalString() ?? 0, CardFormat::currencyCode($response->currencyNumber(), $expected?->currency ?? 'TRY')),
                null,
                $response->toArray(),
            ),
            '01' => ChargeResult::failed($orderId, $response->bankCode() ?? '01', $response->bankMessage(),
                $this->declineType($response->bankCode()), raw: $response->toArray()),
            // Created but not paid yet (e.g. 88 for an unpaid payment page).
            default => ChargeResult::unknown($orderId, 'Order status '.($response->statusCode() ?? '?').'.', $response->toArray()),
        };
    }

    public function declineType(?string $bankCode): DeclineType
    {
        return in_array(str_pad((string) $bankCode, 2, '0', STR_PAD_LEFT), self::HARD_BANK_CODES, true) ? DeclineType::Hard : DeclineType::Soft;
    }

    public function withSavedCard(ChargeResult $result, CardToken $card): ChargeResult
    {
        return new ChargeResult($result->status, $result->idempotencyKey, $result->gatewayPaymentId, $result->charged, $card,
            $result->failureCode, $result->failureMessage, $result->declineType, $result->raw);
    }

    public function invalidRequest(SwitchResponse $response): InvalidGatewayRequest
    {
        return InvalidGatewayRequest::fromResponse('garanti', $response->code(), $response->errorSummary(), $response->toArray());
    }
}
