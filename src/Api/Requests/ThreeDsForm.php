<?php

namespace CashierGaranti\Api\Requests;

use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierGaranti\Api\Signature;
use CashierGaranti\GarantiConfig;
use CashierGaranti\Support\CardFormat;
use CashierGaranti\Support\CustomerFields;
use Illuminate\Support\Str;

/**
 * The browser form posted to /swt3dengine (level 3D_PAY): Switch runs 3D Secure and posts
 * the result back to the return URL.
 */
final class ThreeDsForm
{
    public function __construct(
        private GarantiConfig $config,
        private Signature $signature,
        private CustomerFields $customers,
    ) {
    }

    /**
     * @return array<string, string> the form fields, including hashedData
     */
    public function fields(OnSessionChargeRequest $request, CardData|CardToken $card): array
    {
        $key = $request->idempotencyKey;

        $form = [
            'swtId' => $this->config->switchId,
            'requestId' => $key,
            'level' => '3D_PAY',
            'txnType' => 'sales',
            'orderId' => $key,
            'generateOrderId' => 'N',
            'userId' => $this->config->userId,
            'txnAmount' => $request->amount->toDecimalString(trimZeros: false),
            'txnCurrencyCode' => CardFormat::currencyNumber($request->amount->currency),
            'txnInstallmentCount' => $request->installments > 1 ? (string) $request->installments : '0',
            'companyName' => Str::limit($this->config->companyName, 64, ''),
            'successUrl' => $request->returnUrl,
            'failureUrl' => $request->returnUrl,
            'txnMotoInd' => 'N',
            'txnTimestamp' => now()->format('YmdHis'),
            'lang' => $this->config->lang,
            'refreshTime' => '5',
            'customerIp' => $this->customers->ip($request->customer),
            'customerEmail' => $request->customer->email,
            'customerName' => Str::limit($request->customer->firstName, 50, ''),
            'customerLastName' => Str::limit($request->customer->lastName, 50, ''),
            'customerGsm' => (string) $this->customers->phone($request->customer),
            'acqId' => (string) $this->config->acquirerId,
            'hashVersion' => '2.0',
        ];

        $form += $card instanceof CardToken
            ? ['cardToken' => $card->token, 'additionalData' => $card->customerReference]
            : [
                'cardNumber' => $card->digits(),
                'cardExpireMonth' => CardFormat::month($card->expiryMonth),
                'cardExpireYear' => CardFormat::year($card->expiryYear),
                'cardCvv' => (string) $card->cvc,
            ];

        $form['hashedData'] = $this->signature->threeDsRequest($form);

        return $form;
    }

    /**
     * An auto-submitting HTML page for the fields.
     */
    public function html(array $fields): string
    {
        $inputs = collect($fields)
            ->map(fn ($value, $name) => '<input type="hidden" name="'.e($name).'" value="'.e((string) $value).'">')
            ->implode('');

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>3D Secure</title></head><body>'
            .'<form id="garanti-3ds" method="post" action="'.e($this->config->baseUrl.'/swt3dengine').'">'.$inputs
            .'<noscript><button type="submit">Continue</button></noscript></form>'
            .'<script>document.getElementById("garanti-3ds").submit();</script></body></html>';
    }
}
