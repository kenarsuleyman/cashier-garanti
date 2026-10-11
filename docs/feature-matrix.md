# Feature matrix: cashier-garanti (Garanti BBVA driver for cashier-core) vs Laravel Cashier (Stripe)

Sources (all in `.reference/`, gitignored):
- `garanti-docs/tr/*.md` and `garanti-docs/en/*.md`: all 101 TR + 101 EN pages of https://dev.garantibbva.com.tr, crawled 2026-10-11 (269 URLs including catalog filters). `garanti-docs/clean/` holds the TR pages with navigation stripped, `garanti-docs/raw/` the original HTML and `sanalposilkadimlar.pdf`.
- `samples/switch-php/`: Garanti's official PHP samples for Kart Saklama + Switch (`/assets/switch-php.zip`).

Status: docs read in full. The **Kart Saklama + Switch** API was smoke-tested against the public test environment on 2026-10-11 (results marked 🧪). 3D flows were exercised only up to the bank redirect.

---

## 1. Garanti has two separate APIs

| | **A. Classic Sanal POS (GVP)** | **B. Kart Saklama + Switch** (recommended) |
|---|---|---|
| Transport | XML `GVPSRequest` to `VPServlet`; browser form to `gt3dengine` | JSON REST on `kartsaklamabackend.garanti.com.tr`; browser form to `swt3dengine` |
| Auth | Terminal + `PROVAUT`/`PROVRFN`/`PROVOOS` users; `HashData = SHA512(orderId+terminalId+card+amount+currency+SHA1(pwd+0-padded terminalId))`, ISO-8859-9 | `header{requestId,swtId,userId,timestamp,hashedData}`; `hashedData = UPPER(SHA256(requestId+swtId+userId+timestamp+swtPassword))` |
| Saved cards | **None** | ✅ tokens (`/api/token/*`) |
| Off-session charge | Only with the raw PAN (PCI-DSS scope) | ✅ `/api/payment/token/auth` with a token, no 3D 🧪 |
| Recurring | Bank-run plan (count/frequency/start date, variable amounts fixed up front); no modify/cancel API, no per-charge notification | None (we run the schedule) |
| Response signatures | SHA1 on 3D'siz; 3D callback hash only verifiable on success | SHA256 on every JSON response 🧪 |
| Webhooks | None | None |
| Multi-bank | Garanti only | Routes to Garanti, İş, Akbank, QNB, Ziraat, Halkbank, Yapı Kredi (`bankId`/`acqId`) |

**Decision:** build the driver on **B**. A is what the open-source plugins use, but it cannot store cards, and its bank-run recurring has the same limits that made us drop iyzico's and Sipay's native plans.

---

## 2. Kart Saklama + Switch in detail

**Environments**
- Test: `https://gbtaksimtunel-integration.garanti.com.tr`. Public test credentials: Switch ID `CC82C381E078482AB328943FCCB7100C`, Switch password `123asdASD@` (printed in the docs; not secret).
- Prod: `https://kartsaklamabackend.garanti.com.tr`. The merchant needs a Garanti Sanal POS, then e-mails its terminal number to ETicaretDestek@garantibbva.com.tr to get a **Switch ID**, and sets the Switch password in the panel ("Parola Güncelleme"). For other banks' POSes, credentials are entered in the Switch panel ("Banka Tanımlama").

**Signing**
- Request: `UPPER(SHA256(requestId . swtId . userId . timestamp . swtPassword))`. The timestamp is any string (it is only hashed).
- Response: `UPPER(SHA256(requestId . swtId . returnCode . reasonCode . message . timestamp . swtPassword))`. 🧪 The response `timestamp` arrives as ISO-8601 (`2026-10-10T23:50:54.023+00:00`), but the hash uses it as **epoch milliseconds**. The docs say it is a Unix timestamp.
- 3D form request: `UPPER(SHA256(swtId . orderId . txnType . txnAmount . txnInstallmentCount . successUrl . failureUrl . txnTimestamp . txnCurrencyCode . swtPassword))`, `hashVersion=2.0`. 🧪 Accepted by `swt3dengine`, which forwards to Garanti's `gt3dengine`.
- 3D callback: `UPPER(SHA256(requestId . swtId . returnCode . reasonCode . message . swtPassword))`. ⚠️ It does **not** cover the amount, order id or token, so the driver must confirm the result with an order inquiry, like the Sipay driver does with `checkstatus`.
- Card-entry page callback: `UPPER(SHA256(token . requestId . success . swtPassword))`.

**Tokens (Kart Saklama)**
- `POST /api/token/generate`:
  - `registrationType=F` + full card (number, MM, YY) → token, bin, masked number, bank. 🧪 Works on 4 of the 6 test cards tried; `4282209004348015` and `5549600732695519` return `78/700` "İşleminizi gerçekleştiremiyoruz" (undocumented code).
  - Without card data and with `redirectUrl` → `directUrl` to Garanti's **hosted card-entry page** (single use, 5 minutes). The token is form-posted to `redirectUrl`. 🧪 URL returned. This keeps us out of PCI scope.
  - For non-Garanti cards, Garanti validates with a 0.11 TL sale that is reversed automatically.
- **`additionalData` scopes the token** (max 120). 🧪 The same card + same `additionalData` returns the same token; a different value returns a different token. A sale with the wrong `additionalData` fails with `78/8400` "Token Bulunamadı"; a sale without `additionalData` is still accepted. Use the billable key so tokens never leak across customers and saving a card twice does not duplicate it.
- `POST /api/token/inquiry` (by the original token request's `requestId`), `POST /api/token/removetoken` 🧪, `POST /api/token/updatecardexpire` (new expiry, no 3D), plus a 3D variant of generate/update (`txnType=tokengenerate`/`tokenupdate`, `level=3D`; only through Garanti's POS).
- ❌ There is **no "list a customer's cards" call**. We keep the tokens locally (cashier-core already does).

**Payments (Switch)**
- `POST /api/payment/token/auth` (token) and `/api/payment/auth` (card); `.../preauth` and `/api/payment/postauth` for pre-auth.
  - Amount: decimal string (`"10.50"`). Currency: ISO numeric (`949`).
  - `orderId` (max 36) with `generateOrderId=N` passes our id to the POS unchanged. 🧪
  - 🧪 A token charge of ₺10.50 without 3D was approved (`00/00`, acquirer `00`).
  - 🧪 **A reused `orderId` is rejected** with `12/1200` "Mevcut siparişin durumu sebebiyle işleme izin verilmemektedir". That makes `orderId` a real idempotency key, unlike iyzico.
- 3D: browser form to `/swt3dengine`, `level=3D_PAY`, with `cardToken` or a raw card; `txnType=sales|preauth`. Result posted to `successUrl`/`failureUrl` (`returnCode`, `reasonCode`, `mdStatus`, `orderId`, `authCode`, `txnAmount`, ...). Test OTP: `123456` (Switch docs) or `147852` (test card page).
- Hosted payment page ("SOS", `/api/data/sos`): returns a single-use URL valid for 1 hour, with card and GarantiPay options. ❌ It does not return a token, and the redirect back carries no documented, signed fields. Use it only for one-off payments, confirmed by order inquiry.

**Lookup, refunds, voids**
- `POST /api/inquiry/order` by `orderId`. 🧪 Returns `order{statusCode, finalAmount}` and the **last** transaction: `transaction{requestId, status, txnType, voidInd}`.
  - 🧪 An unknown order returns `12/1202` "Geçerli bir sipariş bulunamadı" (the docs say `01/02`).
  - Docs: `02/04` means a 3D transaction is not finished yet; query again.
- `POST /api/payment/refund` with `originalRequestId` (the **request id** of the sale) + `txnAmount`. 🧪 A partial refund on the same day was approved.
- `POST /api/payment/void` with `originalRequestId`, before end of day. 🧪 Approved on a fresh sale; after the inquiry `voidInd=Y` and `finalAmount=0`. 🧪 A void after a partial refund returned `99/99` (the docs say void the latest transaction first).
- Decline codes: `returnCode 01` plus the acquirer's ISO-8583 code in `acquirerResponse.returnCode`. 🧪 An over-limit amount gave `51`. Hard vs soft can use the standard ISO table (the same approach as the Sipay driver's bank codes).
- Transient codes: `67/6700`, `99/99`, `78/99`, `78/300`, `03/03` (POS unreachable).

**Not offered:** webhooks (Switch has none; only GarantiPay has a status-less notification), customer objects, card listing, subscriptions/plans, invoices, coupons, disputes API.

---

## 3. Mapping onto cashier-core's `Gateway` contract

| Contract method | Garanti (Switch) | Notes |
|---|---|---|
| `saveCard` | `/api/token/generate` (`registrationType=F`, `additionalData=billableKey`) | Raw card data means PCI scope; the hosted card-entry page is preferred |
| `listCards` | ❌ | Return the locally stored methods (or `[]`) |
| `deleteCard` | `/api/token/removetoken` | ⚠️ Tokens are deterministic per card + `additionalData`; deleting one removes it for every local record that shares it |
| `UpdatesCards` | `/api/token/updatecardexpire` | Expiry only |
| `charge` (off-session) | `/api/payment/token/auth` | `orderId` = idempotency key (`generateOrderId=N`), `requestId` = idempotency key, so refunds can use it as `originalRequestId` |
| `beginOnSession` with a card | `swt3dengine`, `level=3D_PAY`, `txnType=sales` | Saving the card: tokenise first (as we now do for iyzico), then 3D with `cardToken` |
| `beginOnSession` without a card | Hosted card-entry page → token, then 3D with the token; or SOS for one-offs | Two redirects to save a card PCI-light |
| `completeOnSession` | Verify the callback hash, then **order inquiry** for amount/status | Callback hash is weak (see §2) |
| `refund` | `/api/payment/refund` (partial OK) or `/api/payment/void` same day | Both by `originalRequestId` |
| `findPayment` | `/api/inquiry/order` | `12/1202` = not found; `02/04` = 3D still pending |
| `parseWebhook` | ❌ | No webhooks; the reconciler covers it |
| `SupportsInstallments` | `/api/inquiry/installment` (in the official samples, not in the docs) + `installmentCount` | |

Capabilities: `saveCardWithoutCharge` ✅, `hostedCheckout` ✅ (SOS), `hostedCheckoutReturnsToken` ❌ (the card-entry page returns a token but charges nothing), `partialRefunds` ✅, `idempotentCharges` ✅ 🧪, `lookupByIdempotencyKey` ✅ 🧪, `signedWebhooks` ❌, currencies TRY (others need terminal permission).

---

## 4. Feature matrix vs Cashier Stripe (with our engine)

| Cashier feature | Garanti driver | How |
|---|---|---|
| Subscriptions, trials, anchors, swaps, proration, quantities, pause, cancel/resume, grace period | ✅ | cashier-core engine |
| Invoices, PDF receipts, coupons, customer balance | ✅ | cashier-core |
| Saved payment methods | ✅ | Kart Saklama tokens |
| Off-session renewals | ✅ 🧪 | Token auth without 3D |
| Dunning, retries, `PaymentActionRequired` | ✅ | cashier-core + ISO decline codes |
| SCA / 3DS | ✅ | `swt3dengine` `3D_PAY` |
| Hosted checkout | ⚠️ | SOS for one-offs (no token); card-entry page + 3D for subscriptions |
| Refunds / partial refunds / voids | ✅ 🧪 | Switch refund/void |
| Reconciliation of unknown outcomes | ✅ 🧪 | Order inquiry by our `orderId` |
| Webhooks | ❌ | None; callbacks + reconciler |
| Pre-auth / capture | ✅ | `preauth` / `postauth` (driver extra) |
| Installments | ✅ | `installmentCount` |
| Multi-bank routing | ➕ | Switch-only bonus (`bankId`) |
| Bonus/reward points, DCC, multi-currency | ➕/⚠️ | Driver extras; foreign currency needs terminal permission |
| GarantiPay wallet | ⚠️ | On-session only, separate JWS API, 4–7 weeks of onboarding; out of scope for v1 |
| Fraud scoring (Cirom Güvende) | — | Optional, needs the raw PAN; out of scope |

---

## 5. Verdict: usable

Garanti is usable for cashier-core, **through Kart Saklama + Switch, not the classic Sanal POS XML API**. Card tokens, token charges without 3D, refunds, voids and lookups by our order id all work in the public test environment. Its duplicate-order protection is stronger than iyzico's.

**Risks and caveats**
1. **Onboarding:** production needs a Garanti Sanal POS, a Switch ID from e-commerce support, and token-payment (non-3D) permission on the terminal. Ask the merchant to confirm that Kart Saklama and non-3D token sales are enabled before relying on renewals.
2. **No webhooks:** results come from synchronous responses, the 3D callback and order inquiry.
3. **Weak 3D callback signature:** always confirm with an order inquiry.
4. **Docs quality:** several contradictions (response timestamp format, unknown-order code, 36 vs 32 character order ids on the classic API, undocumented `78/700`). Trust the sandbox over the docs, as with iyzico and Sipay.
5. **Shared tokens:** a token is shared by every save of the same card under the same `additionalData`. Deleting one local card must not delete the token while another record still uses it.

## 6. Found while building the driver (test environment, 2026-10-11)
- **Our idempotency key is used as both `requestId` and `orderId`.** Keys like `ck_…` (29 characters, with an underscore) are accepted.
  - A reused `requestId` returns `11/1100`, with `errorMap['header.requestId'] = "RequestId daha önce kullanılmış"`. The driver reports it as Unknown.
  - **After a declined sale, the same `orderId` can be charged again** (approved). After a successful sale it is rejected (`12/1200`). Either way, the same key can never charge twice.
- **Order inquiry:**
  - An unknown order returns `12/1202` with `order: {"currencyNum": 0}`, not with no `order` object.
  - A declined order returns `01/01`, with `order.statusCode=01` and `transaction.acquirerReturnCode=51`.
  - An unpaid SOS page has order status `88`, with blank header codes.
  - After a refund, the last transaction is the refund (with its own `requestId`), and `order.statusCode` stays `00`.
- **Refunds:** a full refund on the day of the sale works (`finalAmount=0`).
- **SOS:** `transactionType` must be `auth`, as in the docs example. `sales`, from the field table, returns HTTP 500.
- **Installments:** `/api/inquiry/installment` (from the official samples) returns `{bankId, bankName, installmentList:[{installmentCount, interestRate}]}`.
- **Declines:** the bank's reason is in `acquirerResponse.extraData["transaction.response.sysErrMsg"]` (e.g. "MUSTERI SATIS LIMITI YETERSIZ"). `errorMessage` is usually the generic "İşleminizi gerçekleştiremiyoruz.Tekrar deneyiniz".
- **Test environment quality:**
  - It has 30–60 second outages, with HTTP 500 on token generation and charges (other endpoints stay up).
  - Test cards have a small daily limit: `5549602763692019` declines anything after roughly 100 TL per day with `51`.
  - `4824898262197018` declines everything with `05`.
  - The live suite waits for the environment and retries tokenisation, which is idempotent. The card can be overridden with `GARANTI_SANDBOX_CARD`.

## 7. Browser tests through a deployed test app (2026-10-11)
- **3D_PAY with a saved token** (Shop&Fly Visa, OTP `123456`):
  - The post-back carries `requestId`/`orderId` = our key, `mdStatus=1`, `approved=true`, `authCode`, `retrefNum` and `hashedData`.
  - The hash verifies with the documented formula. The order inquiry confirmed the payment, and a ₺1 refund by our key worked.
- **Hosted payment page (SOS):**
  - The customer enters the card on Garanti's page; nothing is pre-filled, by design.
  - Garanti POSTs to `successUrl` with the same fields as a 3D post-back, plus `usedCardReward`/`usedFirmReward`. This is undocumented.
  - Its `hashedData` uses the **payment's internal request id** (`RQST…`, only visible as `transaction.requestId` in the order inquiry) in place of the posted `requestId`: `UPPER(SHA256(RQST… . swtId . returnCode . reasonCode . message . password))`.
  - The driver relies on the signed order inquiry instead, which also yields that `RQST…` id as `gateway_payment_id`. A ₺1 refund with it as `originalRequestId` worked.

## 8. Open questions for the sandbox (phase 0)
- ~~Full 3D_PAY round trip with a token~~ (done, §7); with a raw card.
- The hosted card-entry page end to end: callback fields and hash.
- Whether `requestId` can be our idempotency key (unique per request: a retry with a new key is a new request anyway).
- Order inquiry while a 3D payment is pending (`02/04`) and after an abandoned 3D.
- Behaviour of `/api/payment/token/auth` on a timeout followed by a retry with the same `orderId` (expected `12/1200`).
- Refund after end of day (the test environment may not run end of day).
