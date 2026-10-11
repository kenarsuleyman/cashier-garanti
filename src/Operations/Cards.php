<?php

namespace CashierGaranti\Operations;

use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierGaranti\Api\Responses\TokenResponse;
use CashierGaranti\Api\Signature;
use CashierGaranti\Api\SwitchClient;
use CashierGaranti\GarantiConfig;
use CashierGaranti\Mapping\ResultMapper;
use CashierGaranti\Support\CardFormat;
use CashierGaranti\Support\CustomerFields;
use CashierGaranti\Support\TokenScope;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Kart Saklama: storing, updating and removing card tokens.
 */
final class Cards
{
    public function __construct(
        private GarantiConfig $config,
        private SwitchClient $client,
        private Signature $signature,
        private CustomerFields $customers,
        private TokenScope $scopes,
        private ResultMapper $mapper,
    ) {
    }

    public function save(CustomerProfile $customer, CardData $card): CardToken
    {
        $scope = $this->scopes->for($customer);

        $response = $this->client->post('/api/token/generate', [
            'registrationType' => 'F',
            'additionalData' => $scope,
            'card' => array_filter([
                'number' => $card->digits(),
                'expireMonth' => CardFormat::month($card->expiryMonth),
                'expireYear' => CardFormat::year($card->expiryYear),
                'holderName' => Str::limit($card->holderName, 50, ''),
            ]),
            'cardHolder' => $this->customers->cardHolder($customer),
        ], as: TokenResponse::class);

        if (! $response->ok() || ! $response->token()) {
            throw $this->mapper->invalidRequest($response);
        }

        if (! $response->verified) {
            throw InvalidSignature::response('garanti', 'token generate');
        }

        return $this->token($response, $scope, (int) $card->expiryMonth, CardFormat::fullYear($card->expiryYear), $card->alias);
    }

    public function delete(CardToken $card): void
    {
        $response = $this->client->post('/api/token/removetoken', ['card' => ['token' => $card->token]]);

        if (! $response->ok()) {
            throw $this->mapper->invalidRequest($response);
        }
    }

    public function updateExpiry(CardToken $card, ?int $month, ?int $year, ?string $holderName): CardToken
    {
        $month ??= $card->expiryMonth;
        $year ??= $card->expiryYear;

        $response = $this->client->post('/api/token/updatecardexpire', ['card' => array_filter([
            'token' => $card->token,
            'expireMonth' => $month !== null ? CardFormat::month($month) : null,
            'expireYear' => $year !== null ? CardFormat::year($year) : null,
            'holderName' => $holderName,
        ])]);

        if (! $response->ok()) {
            throw $this->mapper->invalidRequest($response);
        }

        return new CardToken($card->gateway, $card->customerReference, $card->token, $card->brand, $card->type, $card->lastFour,
            $month, $year !== null ? CardFormat::fullYear($year) : null, $card->bin, $card->bankName, $card->alias, $card->raw);
    }

    /**
     * @return array{url: string, requestId: string}
     */
    public function entryPage(CustomerProfile $customer, string $redirectUrl): array
    {
        $response = $this->client->post('/api/token/generate', [
            'additionalData' => $this->scopes->for($customer),
            'redirectUrl' => $redirectUrl,
        ], as: TokenResponse::class);

        if (! $response->ok() || ! $response->directUrl()) {
            throw $this->mapper->invalidRequest($response);
        }

        return ['url' => $response->directUrl(), 'requestId' => $response->requestId];
    }

    public function fromEntryPage(Request $callback, CustomerProfile $customer, string $requestId): CardToken
    {
        $fields = $callback->all();

        if (! $this->signature->verifyCardPageCallback($fields) || ($fields['requestId'] ?? null) !== $requestId) {
            throw InvalidSignature::callback('garanti');
        }

        if (! filter_var($fields['success'] ?? false, FILTER_VALIDATE_BOOL) || empty($fields['token'])) {
            throw InvalidGatewayRequest::fromResponse('garanti', null, $fields['message'] ?? 'The card was not saved.', $fields);
        }

        $masked = (string) ($fields['maskedCardNum'] ?? '');

        return $this->token(new TokenResponse(['card' => ['token' => $fields['token'], 'maskedNumber' => $masked, 'binNumber' => substr($masked, 0, 6)]], true, $requestId),
            $this->scopes->for($customer));
    }

    private function token(TokenResponse $response, string $scope, ?int $month = null, ?int $year = null, ?string $alias = null): CardToken
    {
        $masked = (string) $response->maskedNumber();
        $bin = $response->bin() ?? substr($masked, 0, 6);

        return new CardToken(
            gateway: $this->config->gateway,
            customerReference: $scope,
            token: (string) $response->token(),
            brand: CardFormat::brand($bin),
            lastFour: $masked !== '' ? substr($masked, -4) : null,
            expiryMonth: $month,
            expiryYear: $year,
            bin: $bin !== '' ? $bin : null,
            bankName: $response->bankName(),
            alias: $alias,
            raw: array_filter(['bankId' => $response->bankId()]),
        );
    }
}
