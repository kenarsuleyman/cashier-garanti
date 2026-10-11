# Cashier Garanti

[Garanti BBVA](https://dev.garantibbva.com.tr) gateway driver for **cashier-core**, a Laravel Cashier-style subscription billing engine.

- **Subscriptions** (trials, proration, quantities, coupons, dunning, receipts…) are run by cashier-core's own engine.
- **This package** uses Garanti's **Kart Saklama + Switch** JSON API. It covers:
  - saving cards as tokens;
  - charging tokens without 3D Secure for renewals;
  - 3D Secure payments (`swt3dengine`, `3D_PAY`) and the Switch payment page;
  - refunds, and order inquiries for reconciliation.
- **It does not use the classic Sanal POS XML API (`VPServlet`).** That API cannot store cards, and its bank-run recurring plans can't be changed or cancelled through the API.
- **Not covered: webhooks.** Garanti has none for Switch; results come from responses, the 3D post-back and order inquiries.

Requires PHP 8.3+ and Laravel 12 or 13.

## Installation

```bash
composer require cashier-core/cashier-core cashier-garanti/cashier-garanti
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=garanti
GARANTI_SWITCH_ID=...
GARANTI_SWITCH_PASSWORD=...
GARANTI_BASE_URL=https://kartsaklamabackend.garanti.com.tr   # the default is the test environment
GARANTI_ACQUIRER_ID=62          # 62 = Garanti; empty lets Switch route by card
GARANTI_SERVER_IP=203.0.113.10  # your server's public IPv4, sent for renewals (no customer present)
```

Without these variables the package uses Garanti's public **test** Switch credentials from the docs.

Then follow the cashier-core README: add the `Billable` trait, define prices in `config/cashier-prices.php`, and schedule `cashier:bill`.

## Requirements on your Garanti account

- **A Garanti Sanal POS.** E-mail its terminal number to ETicaretDestek@garantibbva.com.tr to get a **Switch ID**. Then set the **Switch password** in the Switch panel ("Parola Güncelleme").
- **Kart Saklama (card storage) and token payments without 3D Secure must be enabled.** Renewals charge the saved token without 3D. If the POS refuses non-3D payments (GVPS `0763`), the engine reports "requires action" and sends the customer to the pay page.
- **To route payments to other banks' POS terminals,** enter their credentials in the Switch panel ("Banka Tanımlama").

## How payments map to Garanti

| cashier-core | Garanti (Switch) |
|---|---|
| Idempotency key of each attempt | Both the `requestId` and the `orderId` (`generateOrderId=N`). Garanti rejects a reused request id, and an order id that already has a successful sale (`12/1200`). |
| Customer reference | The token scope (`additionalData`): an HMAC of the billable key, so a token is never shared with or chargeable for another customer |
| Saving a card | `POST /api/token/generate` (`registrationType=F`), or the hosted card entry page (see Extras) |
| Off-session charge (renewals, `charge()`) | `POST /api/payment/token/auth` |
| On-session payment with a new card that is kept | Tokenise first, then 3D with `cardToken`. The card number never crosses the bank redirect. |
| On-session payment with a card that is not kept, or a saved card | 3D form to `/swt3dengine` (`level=3D_PAY`) |
| On-session payment without a card | The Switch payment page (`/api/data/sos`). It does **not** return a reusable token. |
| Callback | The 3D result hash (`requestId`, `swtId`, codes, message) must match. The result is **always confirmed with an order inquiry**, because that hash does not cover the amount. |
| Reconciliation of unknown outcomes | `POST /api/inquiry/order` by order id (`12/1202` = not found, `02/04` = 3D not finished) |
| Refunds | `POST /api/payment/refund` with the sale's request id; partial refunds allowed, and they work on the day of the sale too |
| Saved card expiry | `POST /api/token/updatecardexpire` (`updateCard()`) |
| Card deletion | `POST /api/token/removetoken` |

**Declines.**
- **Hard** (not retried until the card changes): bank codes `04 07 12 14 15 33 36 38 41 43 54 57 62 …`, and dead tokens (`78/8400`, `78/500`, `78/401`, `78/402`).
- **Soft** (retried on the dunning schedule): everything else, e.g. `51`.
- **Unknown** (reconciled, never resent): timeouts, 5xx responses, `99`, `67`, `31`, `03`, `12/1200`, a reused request id, and responses whose signature does not verify.
- **Rejected requests** (`10`, `11`, `83`; validation errors with their `errorMap`) throw `InvalidGatewayRequest`.

## Extras

```php
use CashierCore\Cashier;
use CashierCore\Gateway\Data\Money;

$garanti = Cashier::gateway('garanti');

// Installment options for a BIN.
$garanti->installmentOptions(Money::of(100000, 'TRY'), '554960');

// Save a card on Garanti's hosted card entry page: no card data touches your server, and nothing is charged.
['url' => $url, 'requestId' => $requestId] = $garanti->cardEntryPage($user->cashierCustomerProfile('garanti'), route('cards.saved'));
session(['garanti_card_request' => $requestId]);
return redirect($url);

// In the route Garanti posts back to (exclude it from CSRF):
$card = $garanti->cardFromEntryPage($request, $user->cashierCustomerProfile('garanti'), session('garanti_card_request'));
$user->registerPaymentMethod($card);
```

## Testing

```bash
composer install                   # links ../cashier-core through a path repository
vendor/bin/phpunit                 # offline: the Switch API is faked with Http::fake()
vendor/bin/phpunit --group live    # Garanti's Kart Saklama / Switch test environment
```

The live suite uses the public test Switch credentials from the docs, or `GARANTI_SANDBOX_SWITCH_ID` / `GARANTI_SANDBOX_SWITCH_PASSWORD` if set. It runs against `gbtaksimtunel-integration.garanti.com.tr`:
- saving a card;
- a token charge with response signature verification;
- order inquiry, partial refunds, expiry update and token deletion;
- order-id reuse;
- a decline;
- a subscription renewal through `cashier:bill`;
- the 3D form hand-off to the bank;
- the payment and card entry pages;
- installment options.

Only some published test cards can be tokenised; `5549602763692019` (05/30, CVV 775) works. The 3D OTP is `123456` on the Switch pages, or `147852` on the bank pages.
