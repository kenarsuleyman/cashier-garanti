<?php

namespace CashierGaranti\Api\Requests;

use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use CashierGaranti\GarantiConfig;
use CashierGaranti\Support\CardFormat;
use CashierGaranti\Support\CustomerFields;

/**
 * The order part shared by token payments (/api/payment/token/auth) and the payment page (/api/data/sos).
 *
 * Our idempotency key is the orderId, passed to the POS unchanged (generateOrderId=N).
 */
final class PaymentPayload
{
    public function __construct(private GarantiConfig $config, private CustomerFields $customers)
    {
    }

    public function order(Money $amount, string $key, int $installments): array
    {
        return [
            'txnAmount' => $amount->toDecimalString(trimZeros: false),
            'currencyNumber' => CardFormat::currencyNumber($amount->currency),
            'installmentCount' => $installments > 1 ? (string) $installments : '0',
            'orderId' => $key,
            'generateOrderId' => 'N',
        ];
    }

    public function customer(CustomerProfile $customer): array
    {
        return [
            'cardHolder' => $this->customers->cardHolder($customer),
            'billingAddress' => $this->customers->billingAddress($customer),
        ];
    }

    public function acquirer(): array
    {
        return $this->config->acquirerId !== null ? ['acquirer' => ['bankId' => $this->config->acquirerId]] : [];
    }
}
