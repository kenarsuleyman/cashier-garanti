<?php

namespace CashierGaranti;

use CashierCore\Contracts\ChecksHealth;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Contracts\UpdatesCards;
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
use CashierGaranti\Api\Requests\PaymentPayload;
use CashierGaranti\Api\Requests\ThreeDsForm;
use CashierGaranti\Api\Signature;
use CashierGaranti\Api\SwitchClient;
use CashierGaranti\Mapping\ResultMapper;
use CashierGaranti\Operations\Cards;
use CashierGaranti\Operations\Health;
use CashierGaranti\Operations\OnSessionPayments;
use CashierGaranti\Operations\Payments;
use CashierGaranti\Support\CardFormat;
use CashierGaranti\Support\CustomerFields;
use CashierGaranti\Support\TokenScope;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;

/**
 * Garanti BBVA driver for cashier-core, on the Kart Saklama + Switch JSON API.
 *
 * This class only implements the contract; the work is done by the operations:
 * Cards (Kart Saklama tokens), Payments (token charges, refunds, inquiries) and
 * OnSessionPayments (3D Secure and the payment page).
 *
 * @see docs/feature-matrix.md for behaviour verified in the test environment.
 */
class GarantiGateway implements ChecksHealth, Gateway, SupportsInstallments, UpdatesCards
{
    public function __construct(
        protected GarantiConfig $config,
        protected SwitchClient $client,
        protected Cards $cards,
        protected Payments $payments,
        protected OnSessionPayments $onSession,
        protected Health $health,
    ) {
    }

    public static function make(GarantiConfig $config, ?HttpFactory $http = null): static
    {
        $signature = new Signature($config->switchId, $config->switchPassword);
        $client = new SwitchClient($http ?? app(HttpFactory::class), $signature, $config);
        $customers = new CustomerFields($config);
        $mapper = new ResultMapper;
        $payload = new PaymentPayload($config, $customers);
        $cards = new Cards($config, $client, $signature, $customers, new TokenScope($config), $mapper);
        $payments = new Payments($config, $client, $payload, $mapper);

        return new static(
            $config,
            $client,
            $cards,
            $payments,
            new OnSessionPayments($client, $signature, $payload, new ThreeDsForm($config, $signature, $customers), $cards, $payments, $mapper),
            new Health($config, $client),
        );
    }

    public function name(): string
    {
        return $this->config->gateway;
    }

    public function config(): GarantiConfig
    {
        return $this->config;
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
            currencies: array_keys(CardFormat::CURRENCIES),
            minimumCharge: 100,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        return $this->cards->save($customer, $card);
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
        $this->cards->delete($card);
    }

    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken
    {
        return $this->cards->updateExpiry($card, $expiryMonth, $expiryYear, $holderName);
    }

    // -------------------------------------------------------------- payments

    public function charge(ChargeRequest $request): ChargeResult
    {
        return $this->payments->charge($request);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        return $this->onSession->begin($request);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        return $this->onSession->complete($callback, $context);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->payments->refund($request);
    }

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        return $this->payments->find($lookup);
    }

    /**
     * Kart Saklama / Switch has no webhooks: results come from responses, the 3D post-back
     * and order inquiries.
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        throw InvalidSignature::webhook('garanti');
    }

    public function healthCheck(): array
    {
        return $this->health->check();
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
        return $this->cards->entryPage($customer, $redirectUrl);
    }

    /**
     * The card saved on the card entry page, from its post-back.
     */
    public function cardFromEntryPage(Request $callback, CustomerProfile $customer, string $requestId): CardToken
    {
        return $this->cards->fromEntryPage($callback, $customer, $requestId);
    }

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        $response = $this->client->post('/api/inquiry/installment', array_filter([
            'acquirer' => ['bankId' => $this->config->acquirerId ?? '62'],
            'firmSwtId' => $this->config->switchId,
            'cardBin' => $bin,
        ]));

        return $response->ok() ? $response->toArray() : throw (new ResultMapper)->invalidRequest($response);
    }

    public function client(): SwitchClient
    {
        return $this->client;
    }
}
