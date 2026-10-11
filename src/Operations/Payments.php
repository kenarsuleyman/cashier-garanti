<?php

namespace CashierGaranti\Operations;

use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierGaranti\Api\Requests\PaymentPayload;
use CashierGaranti\Api\Responses\OrderInquiryResponse;
use CashierGaranti\Api\Responses\PaymentResponse;
use CashierGaranti\Api\SwitchClient;
use CashierGaranti\Exceptions\GarantiApiException;
use CashierGaranti\GarantiConfig;
use CashierGaranti\Mapping\ResultMapper;

/**
 * Off-session token charges, refunds and order inquiries.
 *
 * Idempotency: our key is both the Switch requestId and the orderId. Garanti rejects a reused
 * requestId, and an orderId that already has a successful sale (12/1200).
 */
final class Payments
{
    public function __construct(
        private GarantiConfig $config,
        private SwitchClient $client,
        private PaymentPayload $payload,
        private ResultMapper $mapper,
    ) {
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $key = $request->idempotencyKey;

        $body = $this->payload->order($request->amount, $key, $request->installments) + [
            'additionalData' => $request->card->customerReference,
            'card' => ['token' => $request->card->token],
        ] + $this->payload->customer($request->customer) + $this->payload->acquirer();

        try {
            $response = $this->client->post('/api/payment/token/auth', $body, $key, PaymentResponse::class);
        } catch (GarantiApiException $e) {
            return ChargeResult::unknown($key, $e->getMessage());
        }

        return $this->mapper->payment($key, $request->amount, $response);
    }

    /**
     * Verified in the test environment: refunds (full or partial) also work on the day of the sale.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        try {
            $response = $this->client->post('/api/payment/refund', [
                'originalRequestId' => $request->gatewayPaymentId,
                'txnAmount' => $request->amount->toDecimalString(trimZeros: false),
                'cardHolder' => ['ip' => $this->config->serverIp],
            ], $request->idempotencyKey, PaymentResponse::class);
        } catch (GarantiApiException $e) {
            return new RefundResult(false, $request->amount, failureMessage: $e->getMessage());
        }

        return $response->approved()
            ? new RefundResult(true, $request->amount, $response->requestId, raw: $response->toArray())
            : new RefundResult(false, $request->amount, null, $response->bankCode(), $response->bankMessage(), $response->toArray());
    }

    public function find(PaymentLookup $lookup): ?ChargeResult
    {
        $orderId = (string) ($lookup->idempotencyKey ?? $lookup->gatewayPaymentId);

        return $this->mapper->inquiry($orderId, $this->client->post('/api/inquiry/order', ['orderId' => $orderId], as: OrderInquiryResponse::class), $lookup->expectedAmount);
    }
}
