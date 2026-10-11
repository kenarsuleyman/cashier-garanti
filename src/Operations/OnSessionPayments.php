<?php

namespace CashierGaranti\Operations;

use Carbon\CarbonImmutable;
use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierGaranti\Api\Requests\PaymentPayload;
use CashierGaranti\Api\Requests\ThreeDsForm;
use CashierGaranti\Api\Signature;
use CashierGaranti\Api\SwitchClient;
use CashierGaranti\Mapping\ResultMapper;
use Illuminate\Http\Request;

/**
 * Payments the customer completes in the browser: 3D Secure (swt3dengine) and the Switch
 * payment page (SOS).
 */
final class OnSessionPayments
{
    public const FLOW_3DS = '3ds';

    public const FLOW_PAYMENT_PAGE = 'payment_page';

    public function __construct(
        private SwitchClient $client,
        private Signature $signature,
        private PaymentPayload $payload,
        private ThreeDsForm $form,
        private Cards $cards,
        private Payments $payments,
        private ResultMapper $mapper,
    ) {
    }

    public function begin(OnSessionChargeRequest $request): PendingAction
    {
        if ($request->source === null) {
            return $this->paymentPage($request);
        }

        $card = $request->source;
        $state = ['flow' => self::FLOW_3DS];

        // Save a raw card first, then pay with its token through 3D Secure (as the iyzico driver does).
        if ($card instanceof CardData && $request->saveCard) {
            $card = $this->cards->save($request->customer, $card);
            $state['savedCard'] = $card->toArray();
        }

        return PendingAction::html($this->form->html($this->form->fields($request, $card)), $request->idempotencyKey, state: $state);
    }

    public function complete(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $key = $context->idempotencyKey;

        if ($context->state('flow') === self::FLOW_3DS) {
            $fields = $callback->all();

            // The 3D result hash covers only the request id and result codes (not the amount):
            // it proves the post came from Garanti; the order inquiry below is the source of truth.
            if (isset($fields['hashedData']) && (! $this->signature->verifyThreeDsCallback($fields) || ($fields['requestId'] ?? null) !== $key)) {
                throw InvalidSignature::callback('garanti');
            }
        }

        // The payment page's post-back hash uses the payment's internal request id, which only the
        // order inquiry reveals: the inquiry decides either way.
        $result = $this->payments->find(PaymentLookup::byIdempotencyKey($key, $context->amount))
            ?? ChargeResult::failed(
                $key,
                $callback->input('mdStatus') !== null ? 'mdStatus_'.$callback->input('mdStatus') : (string) $callback->input('reasonCode', 'not_completed'),
                (string) ($callback->input('mdErrorMessage') ?: $callback->input('message') ?: 'The payment was not completed.'),
                DeclineType::Authentication,
                raw: $callback->except(['cardNumber', 'cardCvv']),
            );

        if ($result->successful() && ($saved = $context->state('savedCard'))) {
            return $this->mapper->withSavedCard($result, CardToken::fromArray($saved));
        }

        return $result;
    }

    /**
     * The Switch payment page (SOS): card or GarantiPay, 3D Secure, no token returned.
     */
    private function paymentPage(OnSessionChargeRequest $request): PendingAction
    {
        $key = $request->idempotencyKey;

        // Verified: transactionType must be "auth" (the field table's "sales" returns HTTP 500).
        $response = $this->client->post('/api/data/sos', $this->payload->order($request->amount, $key, $request->installments) + [
            'transactionType' => 'auth',
            'authType' => '3D_PAY',
            'motoInd' => 'N',
            'result' => ['successUrl' => $request->returnUrl, 'errorUrl' => $request->returnUrl, 'resultPageCountdown' => 5],
        ] + $this->payload->customer($request->customer) + $this->payload->acquirer(), $key);

        if (! $response->ok() || ! $response->get('url')) {
            throw $this->mapper->invalidRequest($response);
        }

        $expires = rescue(fn () => $response->get('expireDate') ? CarbonImmutable::parse($response->get('expireDate')) : null, null, false);

        return PendingAction::redirect($response->get('url'), $key, $expires, $response->toArray(), ['flow' => self::FLOW_PAYMENT_PAGE]);
    }
}
