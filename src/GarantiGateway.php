<?php

namespace CashierGaranti;

use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Contracts\UpdatesCards;
use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierGaranti\Exceptions\GarantiApiException;
use CashierGaranti\Garanti\Signature;
use CashierGaranti\Garanti\SwitchClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Garanti BBVA driver for cashier-core, on the Kart Saklama + Switch JSON API.
 *
 * Idempotency: our idempotency key is both the Switch requestId and the orderId
 * (generateOrderId=N). Garanti rejects a reused requestId, and an orderId that already
 * has a successful sale (12/1200); payments are looked up with /api/inquiry/order.
 *
 * @see docs/feature-matrix.md for behaviour verified in the test environment.
 */
class GarantiGateway implements Gateway, SupportsInstallments, UpdatesCards
{
    /** Bank (ISO 8583) response codes after which the same card should not be retried. */
    protected const HARD_BANK_CODES = ['03', '04', '07', '12', '14', '15', '33', '36', '38', '41', '43', '54', '57', '62'];

    /** GVPS "3D alanlarını girmelisiniz": the terminal does not accept payments without 3D Secure. */
    protected const NEEDS_3DS_CODES = ['0763'];

    /** Kart Saklama errors meaning the token cannot be used any more. */
    protected const DEAD_TOKEN_REASONS = ['8400', '500', '401', '402'];

    /** Switch return codes for a malformed request (a bug, not a decline). */
    protected const REJECTED_REQUEST_CODES = ['10', '11', '83'];

    /** Transaction types that reverse a sale; they only exist after a successful one. */
    protected const REVERSAL_TYPES = ['refund', 'void', 'partialvoid', 'partialrefund'];

    protected const CURRENCIES = ['TRY' => '949', 'USD' => '840', 'EUR' => '978', 'GBP' => '826'];

    public function __construct(protected SwitchClient $client, protected Signature $signature, protected array $config = [])
    {
    }

    public function name(): string
    {
        return 'garanti';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            saveCardWithoutCharge: true,
            hostedCheckout: true,
            // The Switch payment page (SOS) does not return a card token.
            hostedCheckoutReturnsToken: false,
            partialRefunds: true,
            idempotentCharges: true,
            lookupByIdempotencyKey: true,
            signedWebhooks: false,
            currencies: array_keys(self::CURRENCIES),
            minimumCharge: 100,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        $scope = $this->tokenScope($customer);

        $response = $this->client->post('/api/token/generate', [
            'registrationType' => 'F',
            'additionalData' => $scope,
            'card' => array_filter([
                'number' => $card->digits(),
                'expireMonth' => $this->month($card->expiryMonth),
                'expireYear' => $this->year($card->expiryYear),
                'holderName' => Str::limit($card->holderName, 50, ''),
            ]),
            'cardHolder' => $this->cardHolder($customer),
        ]);

        $token = $response['card']['token'] ?? null;

        if (! $this->ok($response) || ! $token) {
            throw $this->invalidRequest($response);
        }

        if (! $response['_verified']) {
            throw InvalidSignature::response('garanti', 'token generate');
        }

        return $this->cardToken($response['card'], $scope, (int) $card->expiryMonth, (int) $this->fullYear($card->expiryYear), $card->alias);
    }

    /**
     * Kart Saklama has no "list a customer's cards" call: tokens live in cashier_payment_methods.
     */
    public function listCards(CustomerProfile $customer): array
    {
        return [];
    }

    /**
     * Tokens are per card and scope (customer). cashier-core stores one payment method per token,
     * so deleting it never affects another local record.
     */
    public function deleteCard(CardToken $card): void
    {
        $response = $this->client->post('/api/token/removetoken', ['card' => ['token' => $card->token]]);

        if (! $this->ok($response)) {
            throw $this->invalidRequest($response);
        }
    }

    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken
    {
        $month = $expiryMonth ?? $card->expiryMonth;
        $year = $expiryYear ?? $card->expiryYear;

        $response = $this->client->post('/api/token/updatecardexpire', ['card' => array_filter([
            'token' => $card->token,
            'expireMonth' => $month !== null ? $this->month((string) $month) : null,
            'expireYear' => $year !== null ? $this->year((string) $year) : null,
            'holderName' => $holderName,
        ])]);

        if (! $this->ok($response)) {
            throw $this->invalidRequest($response);
        }

        return new CardToken('garanti', $card->customerReference, $card->token, $card->brand, $card->type, $card->lastFour,
            $month, $year !== null ? (int) $this->fullYear((string) $year) : null, $card->bin, $card->bankName, $card->alias, $card->raw);
    }

    // --------------------------------------------------------------- charges

    public function charge(ChargeRequest $request): ChargeResult
    {
        $key = $request->idempotencyKey;

        $body = $this->orderFields($request->amount, $key, $request->installments) + [
            'additionalData' => $request->card->customerReference,
            'card' => ['token' => $request->card->token],
            'cardHolder' => $this->cardHolder($request->customer),
            'billingAddress' => $this->address($request->customer),
        ] + $this->acquirer();

        try {
            $response = $this->client->post('/api/payment/token/auth', $body, $key);
        } catch (GarantiApiException $e) {
            return ChargeResult::unknown($key, $e->getMessage());
        }

        return $this->result($key, $request->amount, $response);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        if ($request->source === null) {
            return $this->paymentPage($request);
        }

        $key = $request->idempotencyKey;
        $card = $request->source;
        $reference = '3d|'.$key;

        // Save a raw card first, then pay with its token through 3D Secure (as the iyzico driver does).
        // The token rides along in the reference for completeOnSession.
        if ($card instanceof CardData && $request->saveCard) {
            $card = $this->saveCard($request->customer, $card);
            $reference .= '|'.implode('|', [$card->token, $card->customerReference, $card->expiryMonth, $card->expiryYear, $card->bin, $card->lastFour]);
        }

        $form = [
            'swtId' => $this->signature->switchId(),
            'requestId' => $key,
            'level' => '3D_PAY',
            'txnType' => 'sales',
            'orderId' => $key,
            'generateOrderId' => 'N',
            'userId' => $this->client->userId(),
            'txnAmount' => $request->amount->toDecimalString(trimZeros: false),
            'txnCurrencyCode' => $this->currency($request->amount->currency),
            'txnInstallmentCount' => $request->installments > 1 ? (string) $request->installments : '0',
            'companyName' => Str::limit((string) ($this->config['company_name'] ?? ''), 64, ''),
            'successUrl' => $request->returnUrl,
            'failureUrl' => $request->returnUrl,
            'txnMotoInd' => 'N',
            'txnTimestamp' => now()->format('YmdHis'),
            'lang' => $this->config['lang'] ?? 'tr',
            'refreshTime' => '5',
            'customerIp' => $this->ip($request->customer),
            'customerEmail' => $request->customer->email,
            'customerName' => Str::limit($request->customer->firstName, 50, ''),
            'customerLastName' => Str::limit($request->customer->lastName, 50, ''),
            'customerGsm' => $this->phone($request->customer),
            'acqId' => (string) ($this->config['acquirer_id'] ?? ''),
            'hashVersion' => '2.0',
        ];

        $form += $card instanceof CardToken
            ? ['cardToken' => $card->token, 'additionalData' => $card->customerReference]
            : [
                'cardNumber' => $card->digits(),
                'cardExpireMonth' => $this->month($card->expiryMonth),
                'cardExpireYear' => $this->year($card->expiryYear),
                'cardCvv' => (string) $card->cvc,
            ];

        $form['hashedData'] = $this->signature->threeDsRequest($form);

        return PendingAction::html($this->autoSubmitForm($this->client->baseUrl().'/swt3dengine', $form), $reference);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $parts = explode('|', (string) $context->gatewayReference);
        $key = $context->idempotencyKey;

        if ($parts[0] === '3d') {
            $fields = $callback->all();

            // The 3D result hash covers only the request id and result codes (not the amount):
            // it proves the post came from Garanti; the order inquiry below is the source of truth.
            if (isset($fields['hashedData']) && (! $this->signature->verifyThreeDsCallback($fields) || ($fields['requestId'] ?? null) !== $key)) {
                throw InvalidSignature::callback('garanti');
            }
        }

        $result = $this->findPayment(PaymentLookup::byIdempotencyKey($key, $context->amount))
            ?? ChargeResult::failed(
                $key,
                (string) ($callback->input('mdStatus') !== null ? 'mdStatus_'.$callback->input('mdStatus') : $callback->input('reasonCode', 'not_completed')),
                (string) ($callback->input('mdErrorMessage') ?: $callback->input('message') ?: 'The payment was not completed.'),
                DeclineType::Authentication,
                raw: $callback->except(['cardNumber', 'cardCvv']),
            );

        if ($result->successful() && count($parts) === 8) {
            [, , $token, $scope, $month, $year, $bin, $lastFour] = $parts;

            return $this->withSavedCard($result, new CardToken(
                gateway: 'garanti',
                customerReference: $scope,
                token: $token,
                brand: $this->brand($bin),
                lastFour: $lastFour ?: null,
                expiryMonth: $month !== '' ? (int) $month : null,
                expiryYear: $year !== '' ? (int) $year : null,
                bin: $bin ?: null,
            ));
        }

        return $result;
    }

    // ---------------------------------------------------------------- refunds

    public function refund(RefundRequest $request): RefundResult
    {
        try {
            // Verified in the test environment: refunds (full or partial) also work on the day of the sale.
            $response = $this->client->post('/api/payment/refund', [
                'originalRequestId' => $request->gatewayPaymentId,
                'txnAmount' => $request->amount->toDecimalString(trimZeros: false),
                'cardHolder' => ['ip' => $this->config['server_ip'] ?? '127.0.0.1'],
            ], $request->idempotencyKey);
        } catch (GarantiApiException $e) {
            return new RefundResult(false, $request->amount, failureMessage: $e->getMessage());
        }

        if ($this->approved($response)) {
            return new RefundResult(true, $request->amount, $response['_requestId'], raw: $this->strip($response));
        }

        [$code, $message] = $this->failure($response);

        return new RefundResult(false, $request->amount, null, $code, $message, $this->strip($response));
    }

    // ----------------------------------------------------------------- lookup

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        $orderId = (string) ($lookup->idempotencyKey ?? $lookup->gatewayPaymentId);
        $response = $this->client->post('/api/inquiry/order', ['orderId' => $orderId]);

        $header = $response['header'] ?? [];
        $returnCode = (string) ($header['returnCode'] ?? '');
        $reasonCode = (string) ($header['reasonCode'] ?? '');
        // An unknown order still comes with an "order" object ({"currencyNum": 0}).
        $order = is_array($response['order'] ?? null) && isset($response['order']['statusCode']) ? $response['order'] : null;
        $transaction = is_array($response['transaction'] ?? null) ? $response['transaction'] : [];

        // Verified: an unknown order is 12/1202 (the docs say 01/02).
        if (! $order && (($returnCode === '12' && $reasonCode === '1202') || ($returnCode === '01' && $reasonCode === '02'))) {
            return null;
        }

        // 3D Secure not finished yet (or abandoned): query again later.
        if ($returnCode === '02' && $reasonCode === '04') {
            return ChargeResult::unknown($orderId, 'The 3D Secure payment is not complete yet.', $this->strip($response));
        }

        if (in_array($returnCode, self::REJECTED_REQUEST_CODES, true)) {
            throw $this->invalidRequest($response);
        }

        if (! $order) {
            return ChargeResult::unknown($orderId, $header['message'] ?? 'Order inquiry failed.', $this->strip($response));
        }

        if (! $response['_verified']) {
            return ChargeResult::unknown($orderId, 'Order inquiry signature mismatch.', $this->strip($response));
        }

        $type = strtolower((string) ($transaction['txnType'] ?? ''));
        $sale = ! in_array($type, self::REVERSAL_TYPES, true);

        return match ((string) ($order['statusCode'] ?? '')) {
            // A sale went through (later refunds and voids do not change that).
            '00' => ChargeResult::succeeded(
                $orderId,
                $sale && ! empty($transaction['requestId']) ? (string) $transaction['requestId'] : $orderId,
                Money::fromDecimal($order['originalAmount'] ?? $lookup->expectedAmount?->toDecimalString() ?? 0, $this->currencyCode($order['currencyNum'] ?? null, $lookup)),
                null,
                $this->strip($response),
            ),
            '01' => ChargeResult::failed(
                $orderId,
                (string) ($transaction['acquirerReturnCode'] ?? $transaction['status'] ?? '01'),
                (string) ($transaction['reasonCodeExplText'] ?? $header['message'] ?? 'The payment was declined.'),
                $this->declineType((string) ($transaction['acquirerReturnCode'] ?? '')),
                raw: $this->strip($response),
            ),
            // Created but not paid yet (e.g. 88 for an unpaid payment page).
            default => ChargeResult::unknown($orderId, 'Order status '.($order['statusCode'] ?? '?').'.', $this->strip($response)),
        };
    }

    // ---------------------------------------------------------------- webhooks

    /**
     * Kart Saklama / Switch has no webhooks: results come from responses, the 3D post-back
     * and order inquiries.
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        throw InvalidSignature::webhook('garanti');
    }

    // ----------------------------------------------------------------- extras

    /**
     * Garanti's hosted card entry page (PCI-light card saving, no charge). Redirect the
     * customer to "url"; the token is form-posted to $redirectUrl. Keep "requestId" (e.g. in
     * the session) and pass it to cardFromEntryPage().
     *
     * @return array{url: string, requestId: string}
     */
    public function cardEntryPage(CustomerProfile $customer, string $redirectUrl): array
    {
        $response = $this->client->post('/api/token/generate', [
            'additionalData' => $this->tokenScope($customer),
            'redirectUrl' => $redirectUrl,
        ]);

        if (! $this->ok($response) || empty($response['directUrl'])) {
            throw $this->invalidRequest($response);
        }

        return ['url' => $response['directUrl'], 'requestId' => $response['_requestId']];
    }

    /**
     * The card saved on the card entry page, from its post-back.
     */
    public function cardFromEntryPage(Request $callback, CustomerProfile $customer, string $requestId): CardToken
    {
        $fields = $callback->all();

        if (! $this->signature->verifyCardPageCallback($fields) || ($fields['requestId'] ?? null) !== $requestId) {
            throw InvalidSignature::callback('garanti');
        }

        if (! filter_var($fields['success'] ?? false, FILTER_VALIDATE_BOOL) || empty($fields['token'])) {
            throw InvalidGatewayRequest::fromResponse('garanti', null, $fields['message'] ?? 'The card was not saved.', $fields);
        }

        $masked = (string) ($fields['maskedCardNum'] ?? '');

        return $this->cardToken(['token' => $fields['token'], 'maskedNumber' => $masked, 'binNumber' => substr($masked, 0, 6)], $this->tokenScope($customer));
    }

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        $response = $this->client->post('/api/inquiry/installment', array_filter([
            'acquirer' => ['bankId' => (string) ($this->config['acquirer_id'] ?? '62')],
            'firmSwtId' => $this->signature->switchId(),
            'cardBin' => $bin,
        ]));

        return $this->ok($response) ? $this->strip($response) : throw $this->invalidRequest($response);
    }

    public function client(): SwitchClient
    {
        return $this->client;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The Switch payment page (SOS): card or GarantiPay, 3D Secure, no token returned.
     */
    protected function paymentPage(OnSessionChargeRequest $request): PendingAction
    {
        $key = $request->idempotencyKey;

        // Verified: transactionType must be "auth" (the field table's "sales" returns HTTP 500).
        $response = $this->client->post('/api/data/sos', $this->orderFields($request->amount, $key, $request->installments) + [
            'transactionType' => 'auth',
            'authType' => '3D_PAY',
            'motoInd' => 'N',
            'cardHolder' => $this->cardHolder($request->customer),
            'billingAddress' => $this->address($request->customer),
            'result' => ['successUrl' => $request->returnUrl, 'errorUrl' => $request->returnUrl, 'resultPageCountdown' => 5],
        ] + $this->acquirer(), $key);

        if (! $this->ok($response) || empty($response['url'])) {
            throw $this->invalidRequest($response);
        }

        $expires = isset($response['expireDate']) ? rescue(fn () => \Carbon\CarbonImmutable::parse($response['expireDate']), null, false) : null;

        return PendingAction::redirect($response['url'], 'sos|'.$key, $expires, $this->strip($response));
    }

    protected function orderFields(Money $amount, string $key, int $installments): array
    {
        return [
            'txnAmount' => $amount->toDecimalString(trimZeros: false),
            'currencyNumber' => $this->currency($amount->currency),
            'installmentCount' => $installments > 1 ? (string) $installments : '0',
            'orderId' => $key,
            'generateOrderId' => 'N',
        ];
    }

    /**
     * Turn a payment response into a ChargeResult.
     */
    protected function result(string $key, Money $amount, array $response): ChargeResult
    {
        $header = $response['header'] ?? [];
        $returnCode = (string) ($header['returnCode'] ?? '');
        $reasonCode = (string) ($header['reasonCode'] ?? '');

        if ($this->approved($response)) {
            if (! $response['_verified']) {
                // A success we cannot verify: reconcile it with the order inquiry.
                return ChargeResult::unknown($key, 'Response signature mismatch.', $this->strip($response));
            }

            return ChargeResult::succeeded($key, $response['_requestId'], $amount, null, $this->strip($response));
        }

        if ($returnCode === '01') {
            [$code, $message] = $this->failure($response);

            if (in_array($code, self::NEEDS_3DS_CODES, true)) {
                return ChargeResult::requiresAction($key, $code, $message, $this->strip($response));
            }

            return ChargeResult::failed($key, $code, $message, $this->declineType((string) $code), raw: $this->strip($response));
        }

        // Kart Saklama errors happen before the bank is contacted.
        if ($returnCode === '78') {
            return ChargeResult::failed($key, '78/'.$reasonCode, $header['message'] ?? 'The saved card cannot be used.',
                in_array($reasonCode, self::DEAD_TOKEN_REASONS, true) ? DeclineType::Hard : DeclineType::Soft, raw: $this->strip($response));
        }

        // Verified: a reused requestId is a validation error. The first attempt with this key exists.
        if (isset($response['errorMap']['header.requestId'])) {
            return ChargeResult::unknown($key, 'The request id was already used.', $this->strip($response));
        }

        if (in_array($returnCode, self::REJECTED_REQUEST_CODES, true)) {
            throw $this->invalidRequest($response);
        }

        // 12/1200 (order already has a sale), 03 (POS unreachable), 31 (POS response not processed),
        // 67, 99 and anything unexpected: the outcome is unknown, reconcile it.
        return ChargeResult::unknown($key, $header['message'] ?? 'Unknown outcome.', $this->strip($response));
    }

    protected function approved(array $response): bool
    {
        return $this->ok($response) && (string) ($response['acquirerResponse']['returnCode'] ?? '00') === '00';
    }

    protected function ok(array $response): bool
    {
        return ($response['header']['returnCode'] ?? null) === '00';
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    protected function failure(array $response): array
    {
        $acquirer = is_array($response['acquirerResponse'] ?? null) ? $response['acquirerResponse'] : [];
        $code = $acquirer['returnCode'] ?? $acquirer['reasonCode'] ?? $response['header']['reasonCode'] ?? null;
        // The bank's own text ("MUSTERI SATIS LIMITI YETERSIZ") says more than errorMessage, which is
        // usually the generic "İşleminizi gerçekleştiremiyoruz.Tekrar deneyiniz".
        $extra = is_array($acquirer['extraData'] ?? null) ? $acquirer['extraData'] : [];
        $message = ($extra['transaction.response.sysErrMsg'] ?? '') ?: ($acquirer['errorMessage'] ?? '') ?: ($extra['transaction.response.errorMsg'] ?? '') ?: ($response['header']['message'] ?? 'The payment was declined.');

        return [$code !== null ? (string) $code : null, (string) $message];
    }

    protected function declineType(string $code): DeclineType
    {
        return in_array(str_pad($code, 2, '0', STR_PAD_LEFT), self::HARD_BANK_CODES, true) ? DeclineType::Hard : DeclineType::Soft;
    }

    protected function withSavedCard(ChargeResult $result, CardToken $card): ChargeResult
    {
        return new ChargeResult($result->status, $result->idempotencyKey, $result->gatewayPaymentId, $result->charged, $card,
            $result->failureCode, $result->failureMessage, $result->declineType, $result->raw);
    }

    protected function cardToken(array $card, string $scope, ?int $month = null, ?int $year = null, ?string $alias = null): CardToken
    {
        $masked = (string) ($card['maskedNumber'] ?? '');
        $bin = (string) ($card['binNumber'] ?? substr($masked, 0, 6));

        return new CardToken(
            gateway: 'garanti',
            customerReference: $scope,
            token: (string) $card['token'],
            brand: $this->brand($bin),
            lastFour: $masked !== '' ? substr($masked, -4) : null,
            expiryMonth: $month,
            expiryYear: $year,
            bin: $bin !== '' ? $bin : null,
            bankName: ($card['bankName'] ?? '') ?: null,
            alias: $alias,
            raw: array_filter(['bankId' => $card['bankId'] ?? null]),
        );
    }

    /**
     * The token scope ("additionalData"): an opaque per-customer value, so a token is never shared
     * between customers and cannot be charged for another one.
     */
    protected function tokenScope(CustomerProfile $customer): string
    {
        if ($customer->gatewayReference) {
            return $customer->gatewayReference;
        }

        $secret = (string) ($this->config['token_scope_secret'] ?? '') ?: (string) config('app.key');

        return 'c'.substr(hash_hmac('sha256', $customer->billableKey, $secret), 0, 39);
    }

    protected function cardHolder(CustomerProfile $customer): array
    {
        return array_filter([
            'name' => Str::limit($customer->firstName, 50, ''),
            'lastName' => Str::limit($customer->lastName, 50, ''),
            'email' => Str::limit($customer->email, 128, ''),
            'gsm' => $this->phone($customer),
            'ip' => $this->ip($customer),
            'nationalNumber' => $customer->identityNumber,
        ], fn ($value) => $value !== null && $value !== '');
    }

    protected function address(CustomerProfile $customer): array
    {
        $address = $customer->billingAddress;

        return array_filter([
            'name' => Str::limit($customer->firstName, 50, ''),
            'lastName' => Str::limit($customer->lastName, 50, ''),
            'email' => $customer->email,
            'gsm' => $this->phone($customer),
            'addressDetail' => Str::limit(trim($address->line1.' '.$address->line2), 256, ''),
            'city' => Str::limit($address->city, 50, ''),
            'country' => Str::limit($address->country, 50, ''),
            'zipCode' => $address->zipCode,
        ], fn ($value) => $value !== null && $value !== '');
    }

    protected function acquirer(): array
    {
        $bank = (string) ($this->config['acquirer_id'] ?? '');

        return $bank !== '' ? ['acquirer' => ['bankId' => $bank]] : [];
    }

    /**
     * Garanti requires an IPv4 address.
     */
    protected function ip(CustomerProfile $customer): string
    {
        return $customer->ip && filter_var($customer->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $customer->ip
            : (string) ($this->config['server_ip'] ?? '127.0.0.1');
    }

    protected function phone(CustomerProfile $customer): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return $digits === '' ? null : (strlen($digits) > 10 ? substr($digits, -10) : $digits);
    }

    protected function currency(string $currency): string
    {
        return self::CURRENCIES[$currency] ?? throw new InvalidGatewayRequest("Garanti does not support {$currency}.");
    }

    protected function currencyCode(mixed $number, PaymentLookup $lookup): string
    {
        return array_search((string) $number, self::CURRENCIES, true) ?: ($lookup->expectedAmount?->currency ?? 'TRY');
    }

    protected function month(string $month): string
    {
        return str_pad(ltrim($month, '0') ?: '0', 2, '0', STR_PAD_LEFT);
    }

    protected function year(string $year): string
    {
        return substr($year, -2);
    }

    protected function fullYear(string $year): string
    {
        return strlen($year) === 2 ? '20'.$year : $year;
    }

    protected function brand(string $number): ?string
    {
        return match (true) {
            $number === '' => null,
            str_starts_with($number, '4') => 'VISA',
            preg_match('/^(5[1-5]|2[2-7])/', $number) === 1 => 'MASTER_CARD',
            preg_match('/^(9792|65)/', $number) === 1 => 'TROY',
            preg_match('/^3[47]/', $number) === 1 => 'AMERICAN_EXPRESS',
            default => null,
        };
    }

    protected function invalidRequest(array $response): InvalidGatewayRequest
    {
        $header = $response['header'] ?? [];
        $code = isset($header['returnCode']) ? $header['returnCode'].'/'.($header['reasonCode'] ?? '') : null;
        $message = $header['message'] ?? null;

        if (! empty($response['errorMap'])) {
            $message .= ': '.collect($response['errorMap'])->map(fn ($error, $field) => "{$field} {$error}")->implode('; ');
        }

        return InvalidGatewayRequest::fromResponse('garanti', $code, $message, $this->strip($response));
    }

    /**
     * Drop the client's bookkeeping keys before storing a response.
     */
    protected function strip(array $response): array
    {
        unset($response['_verified'], $response['_requestId']);

        return $response;
    }

    protected function autoSubmitForm(string $action, array $fields): string
    {
        $inputs = collect($fields)
            ->map(fn ($value, $name) => '<input type="hidden" name="'.e($name).'" value="'.e((string) $value).'">')
            ->implode('');

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>3D Secure</title></head><body>'
            .'<form id="garanti-3ds" method="post" action="'.e($action).'">'.$inputs
            .'<noscript><button type="submit">Continue</button></noscript></form>'
            .'<script>document.getElementById("garanti-3ds").submit();</script></body></html>';
    }
}
