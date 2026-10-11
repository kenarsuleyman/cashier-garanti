<?php

namespace CashierGaranti\Tests\Live;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierGaranti\GarantiGateway;
use CashierGaranti\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Garanti driver against the Kart Saklama / Switch test environment, through the cashier-core engine.
 *
 *   vendor/bin/phpunit --group live
 *
 * Uses the public test Switch credentials from the docs unless GARANTI_SANDBOX_SWITCH_ID /
 * GARANTI_SANDBOX_SWITCH_PASSWORD are set. Only some test cards tokenise (5549602763692019 does).
 */
#[Group('live')]
class LiveTest extends TestCase
{
    protected const TEST_HOST = 'https://gbtaksimtunel-integration.garanti.com.tr';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(self::TEST_HOST, config('cashier-garanti.base_url'), 'The live suite only runs against the Garanti test environment.');

        $this->waitForTestEnvironment();
    }

    /**
     * The test environment has 30-60 second outages (HTTP 500 on every call): wait them out.
     */
    protected function waitForTestEnvironment(): void
    {
        for ($attempt = 1; $attempt <= 12; $attempt++) {
            try {
                $this->gateway()->installmentOptions(Money::of(100, 'TRY'), '554960');

                return;
            } catch (\CashierGaranti\Exceptions\GarantiApiException) {
                sleep(10);
            }
        }

        $this->markTestSkipped('The Garanti test environment is down.');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://cashier-garanti.test');
        $app['config']->set('cashier-garanti.sandbox', true);
        $app['config']->set('cashier-garanti.base_url', self::TEST_HOST);
        $app['config']->set('cashier-garanti.switch_id', static::env('GARANTI_SANDBOX_SWITCH_ID') ?? self::SWITCH_ID);
        $app['config']->set('cashier-garanti.switch_password', static::env('GARANTI_SANDBOX_SWITCH_PASSWORD') ?? self::SWITCH_PASSWORD);
        // The test cards have a small limit (about 100 TL): keep prices low.
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 1250, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
        // Each run gets fresh token scopes, so runs do not share tokens.
        $app['config']->set('cashier-garanti.token_scope_secret', Str::random(32));
    }

    protected static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return $value === false || $value === '' ? null : (string) $value;
    }

    /**
     * The test environment has 30-60 second outages (HTTP 500 on every call). Tokenising is
     * idempotent (same card and scope, same token), so it is safe to retry.
     */
    protected function saveCard($user): \CashierCore\Models\PaymentMethod
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $user->addPaymentMethod($this->card());
            } catch (\CashierGaranti\Exceptions\GarantiApiException $e) {
                if ($attempt === 8) {
                    throw $e;
                }

                sleep(10);
            }
        }
    }

    /**
     * The test cards have a daily sales limit (about 100 TL) that runs out after a few runs
     * ("51 MUSTERI SATIS LIMITI YETERSIZ"). Use another card with GARANTI_SANDBOX_CARD=number,MM,YYYY.
     */
    protected function card(string $number = '5549602763692019'): \CashierCore\Gateway\Data\CardData
    {
        if ($custom = static::env('GARANTI_SANDBOX_CARD')) {
            [$number, $month, $year] = explode(',', $custom);

            return new \CashierCore\Gateway\Data\CardData($number, 'Test Card', $month, $year);
        }

        return parent::card($number);
    }

    protected function gateway(): GarantiGateway
    {
        return app(GarantiGateway::class);
    }

    public function test_saved_card_charge_lookup_refund_and_delete(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);

        $method = $this->saveCard($user);
        $this->assertSame(32, strlen($method->token));
        $this->assertSame($this->card()->lastFour(), $method->last_four);
        // Garanti returns 6 or 8 BIN digits depending on the card.
        $this->assertStringStartsWith(substr($this->card()->digits(), 0, 6), $method->bin);

        // Response signatures verify (ISO timestamps hashed as epoch milliseconds).
        $payment = $user->charge(1050, options: ['description' => 'Live test']);
        $this->assertTrue($payment->isSucceeded());
        $this->assertSame($payment->idempotency_key, $payment->gateway_payment_id);

        $found = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($payment->idempotency_key, $payment->money()));
        $this->assertTrue($found->successful());
        $this->assertSame(1050, $found->charged->amount);
        $this->assertNull($this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_never_sent_'.Str::lower(Str::random(10)))));

        // Partial refund on the day of the sale, by the sale's request id.
        $refund = $payment->refund(250);
        $this->assertTrue($refund->isSucceeded(), 'Refund: '.$refund->failure_code.' '.$refund->failure_message);

        $after = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($payment->idempotency_key, $payment->money()));
        $this->assertTrue($after->successful(), 'A refunded order still had a successful sale.');

        // Expiry update and token removal.
        $updated = $this->gateway()->updateCard($method->toCardToken(), 6, 2031);
        $this->assertSame(2031, $updated->expiryYear);

        $this->gateway()->deleteCard($method->toCardToken());

        try {
            $user->charge(500);
            $this->fail('A deleted token should not be chargeable.');
        } catch (IncompletePayment $e) {
            $this->assertSame(DeclineType::Hard, $e->payment->decline_type);
        }
    }

    public function test_reusing_an_order_id_never_charges_twice(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);
        $card = $this->saveCard($user)->toCardToken();
        $key = 'ck_'.Str::lower(Str::random(26));

        $request = fn (string $requestKey) => new \CashierCore\Gateway\Data\ChargeRequest(
            amount: Money::of(300, 'TRY'), card: $card, customer: $user->cashierCustomerProfile(), idempotencyKey: $requestKey,
            items: [], description: 'Duplicate test',
        );

        $first = $this->gateway()->charge($request($key));
        $this->assertTrue($first->successful(), $first->status->value.' '.$first->failureCode.' '.$first->failureMessage.' '.json_encode($first->raw['header'] ?? []));

        // Same key again (the engine never does this): Garanti refuses the request id, and the order id too.
        $second = $this->gateway()->charge($request($key));
        $this->assertFalse($second->successful());
    }

    public function test_decline_is_soft(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);
        $this->saveCard($user);

        try {
            // The test POS declines very large amounts with 51 (insufficient funds).
            $user->charge(99999900);
            $this->fail('Expected a decline.');
        } catch (IncompletePayment $e) {
            $this->assertSame(PaymentStatus::Failed, $e->payment->status);
            $this->assertSame('51', $e->payment->failure_code);
            $this->assertSame(DeclineType::Soft, $e->payment->decline_type);
        }

        $found = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($e->payment->idempotency_key));
        $this->assertSame('51', $found->failureCode);
    }

    public function test_subscription_renewal_charges_the_saved_token(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);
        $this->saveCard($user);

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();

        $subscription->refresh();
        $last = \CashierCore\Models\Payment::latest('id')->first();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status, 'Renewal: '.$last->failure_code.' '.$last->failure_message);
        $this->assertSame(2, $subscription->invoices()->where('status', 'paid')->count());
    }

    public function test_3ds_form_is_accepted_and_forwarded_to_the_bank(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);
        $this->saveCard($user);

        $checkout = $user->pay(1200, ['payment_method' => $user->defaultPaymentMethod()]);
        $html = $checkout->toResponse(request())->getContent();

        preg_match_all('/name="([^"]+)" value="([^"]*)"/', $html, $matches);
        $form = array_map('html_entity_decode', array_combine($matches[1], $matches[2]));
        $this->assertArrayHasKey('cardToken', $form);

        // Post the form like the browser would: Switch answers with the bank's 3D page (gt3dengine).
        $response = Http::asForm()->post(self::TEST_HOST.'/swt3dengine', $form);
        $this->assertTrue($response->successful());
        $this->assertStringContainsString('gt3dengine', $response->body());

        // Not completed yet.
        $pending = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($checkout->payment()->idempotency_key));
        $this->assertTrue($pending === null || $pending->status->value === 'unknown');
    }

    public function test_hosted_pages(): void
    {
        $user = $this->createCustomer(['email' => 'cashier-garanti+'.Str::lower(Str::random(8)).'@example.com']);

        $checkout = $user->pay(750, ['description' => 'Hosted page']);
        $this->assertStringStartsWith(self::TEST_HOST.'/ui/sos/', $checkout->url());

        $page = $this->gateway()->cardEntryPage($user->cashierCustomerProfile(), 'https://cashier-garanti.test/cards/saved');
        $this->assertStringStartsWith(self::TEST_HOST.'/ui/card/store', $page['url']);
    }

    public function test_installment_options(): void
    {
        $options = $this->gateway()->installmentOptions(Money::of(100000, 'TRY'), '554960');

        $this->assertIsArray($options);
        fwrite(STDERR, PHP_EOL.'installment inquiry: '.mb_substr(json_encode($options, JSON_UNESCAPED_UNICODE), 0, 600).PHP_EOL);
    }
}
