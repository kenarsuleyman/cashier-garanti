<?php

namespace CashierGaranti\Tests\Feature;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Models\Payment;
use CashierGaranti\GarantiGateway;
use CashierGaranti\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class GarantiGatewayTest extends TestCase
{
    protected function gateway(): GarantiGateway
    {
        return app(GarantiGateway::class);
    }

    protected function tokenRoute(): array
    {
        return ['*/api/token/generate' => fn (Request $request) => Http::response($this->tokenGenerated($request))];
    }

    public function test_save_card_scoped_to_the_customer_and_charge_renewals_with_the_token(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => fn (Request $request) => Http::response($this->approved($request)),
        ]);

        $user = $this->createCustomer();
        $method = $user->addPaymentMethod($this->card());

        $this->assertSame('TOKEN00000000000000000000000001', $method->token);
        $this->assertSame('MASTER_CARD', $method->brand);
        $this->assertSame('2019', $method->last_four);
        $this->assertSame(5, $method->exp_month);
        $this->assertSame(2030, $method->exp_year);
        $this->assertSame('T. GARANTİ BANKASI A.Ş.', $method->bank);

        $scope = $user->cashierCustomer()->reference;
        $this->assertMatchesRegularExpression('/^c[0-9a-f]{39}$/', $scope);

        Http::assertSent(function (Request $request) use ($scope) {
            if (! str_ends_with($request->url(), '/api/token/generate')) {
                return false;
            }

            $header = $request['header'];
            $this->assertSame(self::SWITCH_ID, $header['swtId']);
            $this->assertSame($this->signature()->hash($header['requestId'], self::SWITCH_ID, $header['userId'], $header['timestamp']), $header['hashedData']);
            $this->assertSame('F', $request['registrationType']);
            $this->assertSame($scope, $request['additionalData']);
            $this->assertSame(['number' => '5549602763692019', 'expireMonth' => '05', 'expireYear' => '30', 'holderName' => 'Ahmet Yilmaz'], $request['card']);
            $this->assertSame('5350000000', $request['cardHolder']['gsm']);

            return true;
        });

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        $payment = Payment::first();
        $this->assertSame($payment->idempotency_key, $payment->gateway_payment_id);

        Http::assertSent(function (Request $request) use ($payment, $scope) {
            if (! str_ends_with($request->url(), '/api/payment/token/auth')) {
                return false;
            }

            // Our idempotency key is both the requestId and the orderId.
            $this->assertSame($payment->idempotency_key, $request['header']['requestId']);
            $this->assertSame($payment->idempotency_key, $request['orderId']);
            $this->assertSame('N', $request['generateOrderId']);
            $this->assertSame('100.50', $request['txnAmount']);
            $this->assertSame('949', $request['currencyNumber']);
            $this->assertSame('0', $request['installmentCount']);
            $this->assertSame(['token' => 'TOKEN00000000000000000000000001'], $request['card']);
            $this->assertSame($scope, $request['additionalData']);
            $this->assertSame(['bankId' => '62'], $request['acquirer']);
            $this->assertSame('127.0.0.1', $request['cardHolder']['ip']);

            return true;
        });

        // Renewal off-session with the saved token.
        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();
        $this->assertCount(2, Payment::where('status', PaymentStatus::Succeeded)->get());
    }

    public function test_saving_the_same_card_twice_keeps_one_payment_method(): void
    {
        Http::fake($this->tokenRoute());

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());
        $user->addPaymentMethod($this->card());

        $this->assertCount(1, $user->paymentMethods);

        // The second save reuses the customer's scope.
        $scopes = collect(Http::recorded())->map(fn ($pair) => $pair[0]['additionalData'])->unique();
        $this->assertCount(1, $scopes);
    }

    public static function declines(): array
    {
        return [
            'insufficient funds (51)' => ['51', DeclineType::Soft],
            'expired card (54)' => ['54', DeclineType::Hard],
            'stolen card (43)' => ['43', DeclineType::Hard],
            'do not honour (05)' => ['05', DeclineType::Soft],
        ];
    }

    #[DataProvider('declines')]
    public function test_bank_declines(string $code, DeclineType $type): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => fn (Request $request) => Http::response($this->declined($request, $code)),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame($type, $e->payment->decline_type);
            $this->assertSame($code, $e->payment->failure_code);
        }
    }

    public function test_a_dead_token_is_a_hard_decline(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => fn (Request $request) => Http::response($this->respond($request, [], '78', '8400', 'Token Bulunamadı')),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame(DeclineType::Hard, $e->payment->decline_type);
            $this->assertSame('78/8400', $e->payment->failure_code);
        }
    }

    public function test_a_tampered_success_is_unknown_and_reconciled_through_the_order_inquiry(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => function (Request $request) {
                $response = $this->approved($request);
                $response['header']['hashedData'] = str_repeat('A', 64);

                return Http::response($response);
            },
            '*/api/inquiry/order' => fn (Request $request) => Http::response($this->inquiry($request, '00', 50)),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame($payment->idempotency_key, $payment->fresh()->gateway_payment_id);
    }

    public function test_timeouts_are_unknown_and_unknown_orders_are_not_found(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => Http::response('<html>Gateway Timeout</html>', 504),
            // Verified in the test environment: an unknown order is 12/1202.
            '*/api/inquiry/order' => fn (Request $request) => Http::response($this->respond($request, [], '12', '1202', 'Geçerli bir sipariş bulunamadı')),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(16));
        app(BillingRunner::class)->run();

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
    }

    public function test_order_inquiry_outcomes(): void
    {
        $responses = [
            'ck_paid' => fn (Request $request) => $this->inquiry($request, '00', 10.5, 'tokenauth', requestId: 'ck_paid'),
            'ck_refunded' => fn (Request $request) => $this->inquiry($request, '00', 10.5, 'refund', requestId: 'refund-request-id'),
            'ck_declined' => fn (Request $request) => $this->inquiry($request, '01', 10.5, 'tokenauth', '01', '51'),
            'ck_pending3d' => fn (Request $request) => $this->respond($request, [], '02', '04', 'Bekleniyor'),
            'ck_unpaid_page' => fn (Request $request) => $this->respond($request, ['order' => ['orderId' => 'ck_unpaid_page', 'statusCode' => '88'], 'transaction' => ['status' => '01']], '  ', '  ', '  '),
        ];

        Http::fake(['*/api/inquiry/order' => fn (Request $request) => Http::response($responses[$request['orderId']]($request))]);

        $paid = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_paid'));
        $this->assertTrue($paid->successful());
        $this->assertSame(1050, $paid->charged->amount);
        $this->assertSame('ck_paid', $paid->gatewayPaymentId);

        // A later refund is the last transaction: the sale still succeeded, and its request id is the order id.
        $refunded = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_refunded'));
        $this->assertTrue($refunded->successful());
        $this->assertSame('ck_refunded', $refunded->gatewayPaymentId);

        $declined = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_declined'));
        $this->assertSame('51', $declined->failureCode);
        $this->assertSame(DeclineType::Soft, $declined->declineType);

        $this->assertSame('unknown', $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_pending3d'))->status->value);
        $this->assertSame('unknown', $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_unpaid_page'))->status->value);
    }

    public function test_rejected_requests_throw_with_the_error_map(): void
    {
        Http::fake(['*/api/token/generate' => fn (Request $request) => Http::response($this->respond($request, [
            'errorMap' => ['card.expireMonth' => 'Gönderilmesi gereken karakter sayısı: 2'],
        ], '11', '1100', "İstek doğrulama hatası, detay için errorMap'e bakınız"))]);

        try {
            $this->createCustomer()->addPaymentMethod($this->card());
            $this->fail('Expected an exception.');
        } catch (InvalidGatewayRequest $e) {
            $this->assertSame('11/1100', $e->errorCode);
            $this->assertStringContainsString('card.expireMonth', $e->getMessage());
        }
    }

    public function test_3ds_subscription_checkout_tokenises_first_and_confirms_with_the_order_inquiry(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/inquiry/order' => fn (Request $request) => Http::response($this->inquiry($request, '00', 100.5, 'sales')),
            '*/api/payment/token/auth' => fn (Request $request) => Http::response($this->approved($request)),
        ]);

        $user = $this->createCustomer();
        $checkout = $user->newSubscription('default', 'basic-monthly')->checkout(['card' => $this->card(), 'success_url' => 'https://shop.test/welcome']);
        $payment = $checkout->payment();
        $html = $checkout->toResponse(request())->getContent();

        $this->assertStringContainsString('action="https://gbtaksimtunel-integration.garanti.com.tr/swt3dengine"', $html);
        $this->assertStringContainsString('name="cardToken" value="TOKEN00000000000000000000000001"', $html);
        $this->assertStringNotContainsString('cardNumber', $html);
        $this->assertStringContainsString('name="level" value="3D_PAY"', $html);
        $this->assertStringContainsString('name="orderId" value="'.$payment->idempotency_key.'"', $html);

        // The form hash covers what the docs say.
        preg_match_all('/name="([^"]+)" value="([^"]*)"/', $html, $matches);
        $form = array_map('html_entity_decode', array_combine($matches[1], $matches[2]));
        $this->assertSame($this->signature()->threeDsRequest($form), $form['hashedData']);
        $this->assertSame('100.50', $form['txnAmount']);
        $this->assertSame(route('cashier.callback', ['garanti', $payment->id]), $form['successUrl']);

        // Garanti posts the result back.
        $callback = ['swtId' => self::SWITCH_ID, 'requestId' => $payment->idempotency_key, 'returnCode' => '00', 'reasonCode' => '00', 'message' => 'Başarılı', 'mdStatus' => '1', 'orderId' => $payment->idempotency_key];
        $callback['hashedData'] = $this->signature()->hash($callback['requestId'], self::SWITCH_ID, '00', '00', 'Başarılı');

        $this->post(route('cashier.callback', ['garanti', $payment->id]), $callback)
            ->assertRedirect('https://shop.test/welcome?payment='.$payment->id.'&success=1');

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame('TOKEN00000000000000000000000001', $subscription->paymentMethod->token);
        $this->assertSame('2019', $subscription->paymentMethod->last_four);
        $this->assertSame(2030, $subscription->paymentMethod->exp_year);

        // Renewal off-session with the token.
        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();
        $this->assertTrue($subscription->invoices()->first()->isPaid());
    }

    public function test_3ds_with_a_card_that_is_not_saved_posts_the_card(): void
    {
        Http::fake();

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()]);
        $html = $payment->toResponse(request())->getContent();

        $this->assertStringContainsString('name="cardNumber" value="5549602763692019"', $html);
        $this->assertStringContainsString('name="cardExpireYear" value="30"', $html);
        Http::assertNothingSent();
    }

    public function test_forged_3ds_callbacks_are_rejected_without_an_inquiry(): void
    {
        Http::fake();

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();

        $callback = ['swtId' => self::SWITCH_ID, 'requestId' => $payment->idempotency_key, 'returnCode' => '00', 'reasonCode' => '00', 'message' => 'Başarılı'];
        $callback['hashedData'] = (new \CashierGaranti\Garanti\Signature(self::SWITCH_ID, 'wrong'))->hash($payment->idempotency_key, self::SWITCH_ID, '00', '00', 'Başarılı');

        $this->post(route('cashier.callback', ['garanti', $payment->id]), $callback);

        $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'inquiry'));
    }

    public function test_a_failed_3ds_is_an_authentication_decline(): void
    {
        Http::fake(['*/api/inquiry/order' => fn (Request $request) => Http::response($this->respond($request, [], '12', '1202', 'Geçerli bir sipariş bulunamadı'))]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();

        $callback = ['swtId' => self::SWITCH_ID, 'requestId' => $payment->idempotency_key, 'returnCode' => '01', 'reasonCode' => '01', 'message' => 'Hata', 'mdStatus' => '0', 'mdErrorMessage' => 'Not authenticated'];
        $callback['hashedData'] = $this->signature()->hash($payment->idempotency_key, self::SWITCH_ID, '01', '01', 'Hata');

        $this->post(route('cashier.callback', ['garanti', $payment->id]), $callback);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame(DeclineType::Authentication, $payment->decline_type);
        $this->assertSame('mdStatus_0', $payment->failure_code);
    }

    public function test_hosted_payment_page_is_confirmed_by_the_order_inquiry(): void
    {
        Http::fake([
            '*/api/data/sos' => fn (Request $request) => Http::response($this->respond($request, [
                'url' => 'https://gbtaksimtunel-integration.garanti.com.tr/ui/sos/ABC', 'expireDate' => '2026-10-11T01:04:47.722+00:00',
            ])),
            '*/api/inquiry/order' => fn (Request $request) => Http::response($this->inquiry($request, '00', 50, 'auth', requestId: 'sos-payment-request')),
        ]);

        $checkout = $this->createCustomer()->pay(5000, ['success_url' => 'https://shop.test/ok']);
        $payment = $checkout->payment();

        $this->assertSame('https://gbtaksimtunel-integration.garanti.com.tr/ui/sos/ABC', $checkout->url());

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/data/sos')
            && $request['transactionType'] === 'auth'
            && $request['authType'] === '3D_PAY'
            && $request['orderId'] === $payment->idempotency_key
            && $request['txnAmount'] === '50.00'
            && $request['result']['successUrl'] === route('cashier.callback', ['garanti', $payment->id]));

        // The return carries no documented signed fields: the inquiry decides.
        $this->get(route('cashier.callback', ['garanti', $payment->id]))->assertRedirect();

        $this->assertTrue($payment->fresh()->isSucceeded());
        // The sale's own request id, used for refunds.
        $this->assertSame('sos-payment-request', $payment->fresh()->gateway_payment_id);
    }

    public function test_refunds_use_the_sale_request_id(): void
    {
        Http::fake($this->tokenRoute() + [
            '*/api/payment/token/auth' => fn (Request $request) => Http::response($this->approved($request)),
            '*/api/payment/refund' => fn (Request $request) => Http::response($this->respond($request, [
                'orderId' => 'x', 'txnAmount' => $request['txnAmount'], 'acquirerResponse' => ['returnCode' => '00', 'reasonCode' => '00'],
            ])),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());
        $payment = $user->charge(10000);

        $refund = $payment->refund(2500);
        $this->assertTrue($refund->isSucceeded());

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/payment/refund')
            && $request['originalRequestId'] === $payment->idempotency_key
            && $request['txnAmount'] === '25.00'
            && $request['header']['requestId'] === $refund->idempotency_key);
    }

    public function test_card_entry_page(): void
    {
        Http::fake(['*/api/token/generate' => fn (Request $request) => Http::response($this->respond($request, [
            'directUrl' => 'https://gbtaksimtunel-integration.garanti.com.tr/ui/card/store?h=abc',
        ]))]);

        $user = $this->createCustomer();
        $profile = $user->cashierCustomerProfile();

        $page = $this->gateway()->cardEntryPage($profile, 'https://shop.test/cards/saved');
        $this->assertSame('https://gbtaksimtunel-integration.garanti.com.tr/ui/card/store?h=abc', $page['url']);

        Http::assertSent(fn (Request $request) => $request['redirectUrl'] === 'https://shop.test/cards/saved' && ! isset($request['card']));

        $fields = ['token' => 'TOKENPAGE', 'requestId' => $page['requestId'], 'success' => 'true', 'message' => 'Success', 'maskedCardNum' => '554960******1019'];
        $fields['hashedData'] = $this->signature()->hash('TOKENPAGE', $page['requestId'], 'true');

        $card = $this->gateway()->cardFromEntryPage(\Illuminate\Http\Request::create('/', 'POST', $fields), $profile, $page['requestId']);
        $this->assertSame('TOKENPAGE', $card->token);
        $this->assertSame('1019', $card->lastFour);

        $method = $user->registerPaymentMethod($card);
        $this->assertSame($card->customerReference, $user->cashierCustomer()->reference);
        $this->assertTrue($method->is_default);

        $this->expectException(\CashierCore\Exceptions\InvalidSignature::class);
        $this->gateway()->cardFromEntryPage(\Illuminate\Http\Request::create('/', 'POST', ['token' => 'OTHER'] + $fields), $profile, $page['requestId']);
    }

    public function test_webhooks_are_not_supported(): void
    {
        $this->post(route('cashier.webhook', 'garanti'), ['orderId' => 'x'])->assertForbidden();
    }
}
