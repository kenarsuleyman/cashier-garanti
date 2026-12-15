# cashier-garanti

The Garanti BBVA **gateway driver for cashier-core** (`../cashier-core`).
- The subscription engine, invoices, dunning and proration live in cashier-core.
- This package implements `CashierCore\Contracts\Gateway` (`src/GarantiGateway.php`) on Garanti's **Kart Saklama + Switch** JSON API.
- The classic Sanal POS XML API (`VPServlet`) is deliberately not used, because it cannot store cards. The decision is recorded in `docs/feature-matrix.md`.
- Sister drivers: `../cashier-iyzico` and `../cashier-sipay`. Keep the three consistent.

## Reference material (in `.reference/`, which is gitignored)
- `.reference/garanti-docs/`:
  - `tr/` and `en/`: all pages of https://dev.garantibbva.com.tr, crawled 2026-10-11, including the catalog filter pages.
  - `clean/`: the TR pages with navigation stripped. Read these.
  - `raw/`: the original HTML and the Sanal POS "ilk adımlar" PDF.
- `.reference/samples/switch-php/`: Garanti's official PHP samples. **Use them as a reference only.** They show calls the pages don't document, such as `/api/inquiry/installment`.
- `.reference/probes/`: the scripts that probed the test environment.

## Rules
- **Check Garanti behaviour against `.reference/garanti-docs/clean/` and the test environment.** The docs contradict themselves often, and the test environment wins. Record findings in `docs/feature-matrix.md`.
- **Never resend a charge whose outcome is unknown.** `charge()` returns `ChargeResult::unknown()` on transport errors, 5xx responses, a signature mismatch on success, `12/1200` or a reused request id. The core then reconciles through `findPayment()` (order inquiry).
- **The 3D post-back hash does not cover the amount, order or token.** Always confirm on-session payments with the order inquiry.

## Facts verified in the test environment (2026-10-11)
- **Response signature:** the `header.hashedData` timestamp is ISO-8601 on the wire but is hashed as epoch milliseconds.
- **Idempotency:**
  - A reused `requestId` returns `11/1100`, with `errorMap['header.requestId']`.
  - An `orderId` that already has a successful sale returns `12/1200`.
  - After a **declined** sale, the same `orderId` can be charged again.
- **Order inquiry:**
  - An unknown order is `12/1202` and comes with `order: {currencyNum: 0}`; the docs say `01/02`.
  - An unpaid payment page has order status `88`.
- **Token scope:** the same card with the same `additionalData` returns the same token. A charge with another customer's `additionalData` fails with `78/8400`.
- **Test cards:**
  - `4282209004348015` and `5549600732695519` fail tokenisation with `78/700`.
  - Token generation for new scopes started returning HTTP 500 after many calls (an outage or limit in the test environment).
- **Payment page (SOS):** `transactionType` must be `auth`; `sales` returns HTTP 500.
- **Refunds:** full and partial refunds work on the day of the sale. A void after a partial refund fails with `99`.
- **3D and SOS post-backs (browser test):**
  - The 3D post-back hash verifies with the documented formula.
  - The SOS post-back hash uses the payment's internal `RQST…` request id, which is only available from the order inquiry. The inquiry decides either way.
  - Refunds by our key (API and 3D payments) and by `RQST…` (SOS payments) work.
- **Installments:** `/api/inquiry/installment` returns `installmentList[{installmentCount, interestRate}]`.

## Development
- cashier-core is linked from `../cashier-core` through a path repository when that folder exists; otherwise it comes from Packagist.
- Tests: `php vendor/bin/phpunit`. The API is faked with `Http::fake()`; `TestCase::respond()` builds a correctly signed response header.
- Live tests: `php vendor/bin/phpunit --group live`. They use the public test credentials and run only against `gbtaksimtunel-integration.garanti.com.tr`.
- Layout (see the README's "Code layout"):
  - `src/GarantiGateway.php`: a thin contract implementation; `GarantiGateway::make(GarantiConfig)` wires everything.
  - `src/Operations/*`: the work (Cards, Payments, OnSessionPayments, Health).
  - `src/Api/SwitchClient.php`: JSON with the signed header. It returns typed `Api/Responses/*`, with a `verified` flag, and dispatches core `GatewayCalled` with card data masked.
  - `src/Api/Signature.php`: all hashes (request, response, 3D form, 3D post-back, card entry page).
  - `src/Mapping/ResultMapper.php`: response to `ChargeResult` and decline types.
  - `src/Support/*`: driver-local helpers. They are deliberately not shared with other drivers.
- Driver data for on-session payments goes in `PendingAction::$state` (`flow`, `savedCard`), not in reference strings.
- Config: `GarantiConfig::fromConfig()` validates it; there is an explicit `sandbox` flag, and `connections` for several merchant accounts (`garanti:storeB`).
