<?php

namespace CashierGaranti\Tests;

use CashierCore\CashierServiceProvider;
use CashierCore\Gateway\Data\CardData;
use CashierGaranti\Api\Signature;
use CashierGaranti\GarantiServiceProvider;
use CashierGaranti\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected const SWITCH_ID = 'CC82C381E078482AB328943FCCB7100C';

    protected const SWITCH_PASSWORD = '123asdASD@';

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class, GarantiServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');
        $app['config']->set('cashier.gateway', 'garanti');
        $app['config']->set('cashier-garanti.sandbox', true);
        $app['config']->set('cashier-garanti.switch_id', self::SWITCH_ID);
        $app['config']->set('cashier-garanti.switch_password', self::SWITCH_PASSWORD);
        $app['config']->set('cashier-garanti.base_url', 'https://gbtaksimtunel-integration.garanti.com.tr');
        $app['config']->set('cashier-garanti.company_name', 'Shop');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/kenarsuleyman/cashier-core/database/migrations');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'address' => 'Altunizade Mah. No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zip_code' => '34742',
        ], $attributes));
    }

    protected function card(string $number = '5549602763692019'): CardData
    {
        return new CardData($number, 'Ahmet Yilmaz', '05', '2030', '775');
    }

    protected function signature(): Signature
    {
        return new Signature(self::SWITCH_ID, self::SWITCH_PASSWORD);
    }

    /**
     * A Switch response for $request, with a header signed like Garanti signs it
     * (ISO timestamp, hashed as epoch milliseconds).
     */
    protected function respond(Request $request, array $body = [], string $returnCode = '00', string $reasonCode = '00', string $message = 'Başarılı'): array
    {
        $timestamp = '2026-10-10T23:50:54.023+00:00';
        $header = [
            'requestId' => $request['header']['requestId'],
            'swtId' => self::SWITCH_ID,
            'returnCode' => $returnCode,
            'reasonCode' => $reasonCode,
            'message' => $message,
            'timestamp' => $timestamp,
        ];
        $header['hashedData'] = $this->signature()->hash($header['requestId'], self::SWITCH_ID, $returnCode, $reasonCode, $message, Signature::epochMillis($timestamp));

        return ['header' => $header] + $body;
    }

    protected function approved(Request $request, array $extra = []): array
    {
        return $this->respond($request, [
            'orderId' => $request['orderId'],
            'txnAmount' => $request['txnAmount'],
            'card' => ['token' => $request['card']['token'] ?? '', 'binNumber' => '554960', 'maskedNumber' => '554960******2019'],
            'acquirerId' => '62',
            'acquirerResponse' => ['orderId' => $request['orderId'], 'returnCode' => '00', 'reasonCode' => '00', 'errorMessage' => '', 'authCode' => '471879', 'retRefNum' => '107603475340'],
            'vposOrderId' => $request['orderId'],
        ] + $extra);
    }

    protected function declined(Request $request, string $bankCode, string $message = 'İşleminizi gerçekleştiremiyoruz.Tekrar deneyiniz'): array
    {
        return $this->respond($request, [
            'orderId' => $request['orderId'],
            'acquirerResponse' => ['returnCode' => $bankCode, 'reasonCode' => $bankCode, 'errorMessage' => $message],
        ], '01', '01', 'İşlem acquirer tarafından onaylanmadı');
    }

    protected function tokenGenerated(Request $request, string $token = 'TOKEN00000000000000000000000001'): array
    {
        return $this->respond($request, ['card' => [
            'token' => $token, 'binNumber' => '554960', 'bankId' => '62', 'maskedNumber' => '554960******2019', 'bankName' => 'T. GARANTİ BANKASI A.Ş.',
        ]]);
    }

    protected function inquiry(Request $request, string $status, float $amount, string $txnType = 'tokenauth', string $txnStatus = '00', ?string $acquirerCode = '00', ?string $requestId = null): array
    {
        return $this->respond($request, [
            'order' => ['orderId' => $request['orderId'], 'statusCode' => $status, 'finalAmount' => $amount, 'originalAmount' => $amount, 'currencyNum' => 949, 'vposOrderId' => $request['orderId']],
            'transaction' => ['requestId' => $requestId ?? $request['orderId'], 'status' => $txnStatus, 'txnAmount' => $amount, 'txnType' => $txnType, 'voidInd' => 'N', 'acquirerReturnCode' => $acquirerCode, 'reasonCodeExplText' => 'Başarılı'],
        ], $status === '00' ? '00' : '01', $status === '00' ? '00' : '01');
    }
}
